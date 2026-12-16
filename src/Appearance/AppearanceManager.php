<?php

declare(strict_types=1);

namespace SiteBuilder\Core\Appearance;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SiteBuilder\Core\Composition\CompositionData;
use SiteBuilder\Core\Composition\CompositionResolver;
use SiteBuilder\Core\Composition\PublishedPartReference;
use SiteBuilder\Core\Content\CanonicalJson;
use SiteBuilder\Core\Content\Document;
use SiteBuilder\Core\Content\DocumentValidator;
use SiteBuilder\Core\Content\JsonObject;
use SiteBuilder\Core\Design\DesignCatalog;
use SiteBuilder\Core\Exceptions\WriteConflict;
use SiteBuilder\Core\Models\Page;
use SiteBuilder\Core\Persistence\ActorIdentity;
use SiteBuilder\Core\Rendering\LayoutRegistry;
use SiteBuilder\Core\Rendering\LocaleCatalog;
use SiteBuilder\Core\Rendering\RenderContext;
use SiteBuilder\Core\SiteParts\ContentDependencies;
use SiteBuilder\Core\SiteParts\SitePart;
use SiteBuilder\Core\SiteParts\SitePartAccess;
use SiteBuilder\Core\SiteParts\SitePartCommands;
use SiteBuilder\Core\SiteParts\SitePartLocks;
use SiteBuilder\Core\SiteParts\SitePartRevision;
use Throwable;

/** Independent site publication: page documents and their content drafts never change. */
final class AppearanceManager
{
    public function __construct(private AppearanceCatalog $catalog, private AppearanceRuntime $runtime, private CanonicalJson $json, private SitePartAccess $parts) {}

    public function available(): bool
    {
        return $this->runtime->available() && $this->catalog->all() !== [];
    }

    public function defaults(): array
    {
        $style = array_key_first($this->catalog->all());
        if ($style === null) {
            throw ValidationException::withMessages(['appearance' => 'Install a compatible appearance style first.']);
        }

        return ['version' => 1, 'style' => $style, 'preset' => array_key_first($this->catalog->get($style)->presets()), 'settings' => [], 'header_id' => null, 'footer_id' => null, 'header_ref' => null, 'footer_ref' => null];
    }

    public function validateDraft(array $draft): array
    {
        return $this->normalize($draft);
    }

    public function draft(Authenticatable $actor): array
    {
        $this->authorize($actor, 'viewAny');
        $this->requireAvailable();
        $state = SiteAppearance::query()->find(1);

        return ['data' => $state === null ? $this->suggestedDefaults($actor) : $this->normalize($state->draft), 'version' => $state?->write_version ?? 0, 'published' => $state?->current_revision_id];
    }

    public function saveDraft(Authenticatable $actor, array $draft, int $expectedVersion): array
    {
        $this->authorize($actor, 'update');
        $this->requireAvailable();
        $draft = $this->normalize($draft);
        $selected = $this->selectedParts($actor, $draft, 'view');
        foreach ($selected as $slot => $part) {
            if (($draft[$slot.'_ref'] ?? null) !== null) {
                app(CompositionResolver::class)->revision(PublishedPartReference::from($draft[$slot.'_ref']), $slot, $actor, true);
            }
        }

        return DB::transaction(function () use ($actor, $draft, $expectedVersion): array {
            DB::table('site_builder_appearances')->insertOrIgnore(['id' => 1, 'draft' => json_encode($this->defaults(), JSON_THROW_ON_ERROR), 'write_version' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $state = SiteAppearance::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            if ($state->write_version !== $expectedVersion) {
                throw new WriteConflict('stale_version', $state->write_version);
            }
            $ids = array_values(array_filter([$draft['header_id'], $draft['footer_id']]));
            sort($ids, SORT_STRING);
            SitePart::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
            $selected = $this->selectedParts($actor, $draft, 'view');
            foreach ($selected as $slot => $part) {
                if (($draft[$slot.'_ref'] ?? null) !== null) {
                    app(CompositionResolver::class)->withCurrentReads(fn () => app(CompositionResolver::class)->revision(PublishedPartReference::from($draft[$slot.'_ref']), $slot, $actor, true));
                }
            }
            if (! $this->json->equals($state->draft, $draft)) {
                $state->forceFill(['draft' => $draft, 'write_version' => $state->write_version + 1])->save();
            }
            $this->syncDraftDependencies($state);

            return ['data' => $state->draft, 'version' => $state->write_version, 'published' => $state->current_revision_id];
        }, 3);
    }

    public function review(Authenticatable $actor, int $expectedVersion): array
    {
        $this->authorize($actor, 'publish');
        $this->requireAvailable();
        $state = SiteAppearance::query()->findOrFail(1);
        if ($state->write_version !== $expectedVersion) {
            throw new WriteConflict('stale_version', $state->write_version);
        }
        $report = $this->scan($actor, $state);

        return $this->visibleReport($actor, $report);
    }

    /** Resolve selected resource drafts only for an authorized private preview/review. */
    public function withDraftAppearance(Authenticatable $actor, array $draft, Closure $callback): mixed
    {
        $draft = $this->normalize($draft);
        $parts = $this->selectedParts($actor, $draft, 'preview');
        $virtual = [];
        $appearance = ['version' => 1, 'style' => $draft['style'], 'preset' => $draft['preset'], 'settings' => $draft['settings'], 'header' => null, 'footer' => null];
        foreach ($parts as $slot => $part) {
            $this->parts->authorize($actor, 'use', $part);
            if (($draft[$slot.'_ref'] ?? null) !== null) {
                $reference = PublishedPartReference::from($draft[$slot.'_ref']);
                app(CompositionResolver::class)->revision($reference, $slot, $actor, true);
                $appearance[$slot] = (array) $reference->jsonSerialize();

                continue;
            }
            $reference = new PublishedPartReference($part->id, (string) Str::uuid(), $this->json->digest($part->draft_payload));
            $revision = new SitePartRevision;
            $revision->forceFill(['id' => $reference->revisionId, 'resource_id' => $part->id, 'kind' => $part->kind, 'payload' => $part->draft_payload, 'digest' => $reference->digest, 'withdrawn_at' => null]);
            $virtual[$reference->revisionId] = [$part, $revision];
            $appearance[$slot] = (array) $reference->jsonSerialize();
        }
        $reader = function (PublishedPartReference $reference) use ($virtual): array {
            if (isset($virtual[$reference->revisionId])) {
                return $virtual[$reference->revisionId];
            }
            $part = SitePart::query()->findOrFail($reference->resourceId);
            $revision = SitePartRevision::query()->findOrFail($reference->revisionId);

            return [$part, $revision];
        };

        return app(CompositionResolver::class)->withRevisionReader($reader, fn () => $callback($appearance, $parts));
    }

    /** @param array<int, list<string>> $regionApprovals Explicit replacements for this review, keyed by page. */
    public function publish(Authenticatable $actor, int $expectedVersion, string $reviewFingerprint, array $regionApprovals = []): SiteAppearanceRevision
    {
        $identity = $this->authorize($actor, 'publish');
        $this->requireAvailable();

        return DB::transaction(function () use ($actor, $identity, $expectedVersion, $reviewFingerprint, $regionApprovals): SiteAppearanceRevision {
            $state = SiteAppearance::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            if ($state->write_version !== $expectedVersion) {
                throw new WriteConflict('stale_version', $state->write_version);
            }
            // Page locks precede resource locks, as in the existing composition commands.
            Page::query()->orderBy('id')->lockForUpdate()->get(['id']);
            $draft = $this->normalize($state->draft);
            $partIds = array_values(array_filter([$draft['header_id'], $draft['footer_id']]));
            sort($partIds, SORT_STRING);
            SitePart::query()->whereIn('id', $partIds)->orderBy('id')->lockForUpdate()->get(['id']);
            $report = $this->scan($actor, $state);
            if (! preg_match('/^[a-f0-9]{64}$/D', $reviewFingerprint) || ! hash_equals($report['fingerprint'], $reviewFingerprint)) {
                throw ValidationException::withMessages(['appearance' => 'Pages, shared resources or the draft changed. Review the site appearance again.']);
            }
            foreach ($report['exclusions'] as $page) {
                if ($this->fallbackProblem($page, lock: true) !== null) {
                    throw ValidationException::withMessages(['appearance' => 'A page cannot safely return to its own appearance. Repair its layout or shared regions, or choose Follow site style.']);
                }
            }
            $selected = $this->selectedParts($actor, $draft, 'view');
            uasort($selected, fn (SitePart $a, SitePart $b): int => strcmp($a->id, $b->id));
            $references = ['header' => null, 'footer' => null];
            foreach ($selected as $slot => $part) {
                $this->parts->authorize($actor, 'use', $part);
                if (($draft[$slot.'_ref'] ?? null) !== null) {
                    $reference = PublishedPartReference::from($draft[$slot.'_ref']);
                    app(CompositionResolver::class)->revision($reference, $slot, $actor, true);
                    $references[$slot] = (array) $reference->jsonSerialize();

                    continue;
                }
                $current = $part->current_revision_id === null ? null : $part->revisions()->whereKey($part->current_revision_id)->first();
                if ($current === null || $current->withdrawn_at !== null || ! hash_equals($current->digest, $this->json->digest($current->payload)) || ! hash_equals($current->digest, $this->json->digest($part->draft_payload))) {
                    $lease = app(SitePartLocks::class)->acquire($actor, $part->id);
                    app(SitePartCommands::class)->publish($actor, $part->id, $lease->token, $lease->writeVersion, $this->json->digest($part->draft_payload), 'Site appearance publication');
                    app(SitePartLocks::class)->release($actor, $part->id, $lease->token);
                    $part->refresh();
                    $current = $part->revisions()->whereKey($part->current_revision_id)->firstOrFail();
                }
                $references[$slot] = (array) $current->reference()->jsonSerialize();
            }
            $payload = ['version' => 1, 'style' => $draft['style'], 'preset' => $draft['preset'], 'settings' => $draft['settings'], ...$references];
            $payload = $this->runtime->published($payload);
            $dependencyDocument = $this->dependencyDocument($payload);
            $dependencyContext = new RenderContext(app(LocaleCatalog::class)->default(), 'preview', layout: $this->runtime->previewLayout($payload));
            app(CompositionResolver::class)->lockReferences($dependencyDocument, $dependencyContext, $actor);
            $assignments = $this->assignments($actor, $report, $payload, $regionApprovals);
            $revision = new SiteAppearanceRevision;
            $revision->forceFill(['id' => (string) Str::uuid(), 'sequence' => ((int) SiteAppearanceRevision::query()->max('sequence')) + 1, 'payload' => $payload, 'digest' => $this->json->digest($payload), 'created_by' => $identity->id, 'created_by_type' => $identity->type, 'published_at' => now()])->save();
            $state->forceFill(['current_revision_id' => $revision->id, 'write_version' => $state->write_version + 1])->save();
            $this->syncDraftDependencies($state);
            foreach (array_chunk($assignments, 200, preserve_keys: true) as $batch) {
                $now = now();
                $rows = array_map(fn (int $id, string $mode): array => ['page_id' => $id, 'mode' => $mode, 'pending_mode' => null, 'revision_id' => $revision->id, 'created_at' => $now, 'updated_at' => $now], array_keys($batch), $batch);
                DB::table('site_builder_appearance_pages')->upsert($rows, ['page_id'], ['mode', 'pending_mode', 'revision_id', 'updated_at']);
            }
            foreach (array_chunk(array_keys($report['exclusions']), 200) as $ids) {
                DB::table('site_builder_appearance_pages')->whereIn('page_id', $ids)->where('pending_mode', 'exclude')->update(['mode' => 'exclude', 'pending_mode' => null, 'revision_id' => null, 'updated_at' => now()]);
            }
            app(ContentDependencies::class)->syncDocument('appearance-revision', $revision->id, 'published', (string) $revision->sequence, $dependencyDocument);

            return $revision;
        }, 3);
    }

    public function restore(Authenticatable $actor, string $revisionId, int $expectedVersion): array
    {
        $this->authorize($actor, 'restore');
        $revision = SiteAppearanceRevision::query()->findOrFail($revisionId);
        if (! hash_equals($revision->digest, $this->json->digest($revision->payload))) {
            throw ValidationException::withMessages(['appearance' => 'The historical appearance failed its integrity check.']);
        }
        $payload = $this->runtime->published($revision->payload);
        // Restoring sets a draft. Review and publish it separately.
        $draft = ['version' => 1, 'style' => $payload['style'], 'preset' => $payload['preset'], 'settings' => $payload['settings'], 'header_id' => $payload['header']['resourceId'] ?? null, 'footer_id' => $payload['footer']['resourceId'] ?? null, 'header_ref' => $payload['header'], 'footer_ref' => $payload['footer']];

        return $this->saveDraft($actor, $draft, $expectedVersion);
    }

    public function dependencyDocument(array $payload): Document
    {
        $composition = (object) ['version' => 1];
        foreach (['header', 'footer'] as $slot) {
            if (($payload[$slot] ?? null) !== null) {
                $composition->{$slot} = PublishedPartReference::from($payload[$slot])->jsonSerialize();
            }
        }

        return new Document(extensions: new JsonObject(['site-builder.render' => (object) ['version' => 1, 'composition' => $composition]]));
    }

    /** Newly created pages follow the current site style when their layout and content fit. */
    public function assignNewPage(Page $page): void
    {
        if (! $this->available()) {
            return;
        }
        $state = DB::transactionLevel() > 0 ? SiteAppearance::query()->whereKey(1)->lockForUpdate()->first() : SiteAppearance::query()->find(1);
        $revision = $state?->current_revision_id === null ? null : SiteAppearanceRevision::query()->find($state->current_revision_id);
        if ($revision === null || ! hash_equals($revision->digest, $this->json->digest($revision->payload))) {
            return;
        }
        $appearance = $this->runtime->published($revision->payload);
        if ($this->reason($page, $appearance) !== null) {
            return;
        }
        DB::table('site_builder_appearance_pages')->insert(['page_id' => $page->id, 'mode' => 'follow', 'pending_mode' => null, 'revision_id' => $revision->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Page content can be published only if it renders under its assigned site appearance. */
    public function validatePagePublication(Page $page, Document $document, array $locales): void
    {
        $appearance = $this->runtime->forPage($page);
        if ($appearance === null) {
            return;
        }
        $layout = $this->runtime->layout($page->layout, $appearance);
        $projected = $this->runtime->project($document, $appearance);
        $context = new RenderContext(app(LocaleCatalog::class)->default(), 'public', $page->id, $layout);
        app(CompositionResolver::class)->lockReferences($projected, $context);
        app(DocumentValidator::class)->validate($projected, true, $locales, $context);
    }

    /** Stage an explicit per-page exception; it becomes live with the next site publication. */
    public function stagePageFollowing(Authenticatable $actor, int $pageId, bool $follow, int $expectedVersion): int
    {
        $this->authorize($actor, 'update');
        $this->requireAvailable();

        return DB::transaction(function () use ($actor, $pageId, $follow, $expectedVersion): int {
            $state = SiteAppearance::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            if ($state->write_version !== $expectedVersion) {
                throw new WriteConflict('stale_version', $state->write_version);
            }
            $page = Page::query()->whereKey($pageId)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('update', $page);
            $binding = DB::table('site_builder_appearance_pages')->where('page_id', $pageId)->first();
            DB::table('site_builder_appearance_pages')->updateOrInsert(['page_id' => $pageId], ['mode' => $binding->mode ?? 'legacy', 'revision_id' => $binding->revision_id ?? null, 'pending_mode' => $follow ? 'follow' : 'exclude', 'updated_at' => now(), 'created_at' => $binding->created_at ?? now()]);
            $state->forceFill(['write_version' => $state->write_version + 1])->save();
            $this->syncDraftDependencies($state);

            return $state->write_version;
        }, 3);
    }

    private function normalize(array $draft): array
    {
        if (array_diff(array_keys($draft), ['version', 'style', 'preset', 'settings', 'header_id', 'footer_id', 'header_ref', 'footer_ref']) !== [] || ($draft['version'] ?? null) !== 1 || ! is_string($draft['style'] ?? null) || ! is_string($draft['preset'] ?? null) || ! is_array($draft['settings'] ?? null)) {
            throw ValidationException::withMessages(['appearance' => 'The appearance draft has an unsupported format.']);
        }
        $style = $this->catalog->get($draft['style']);
        $settings = $style->settings($draft['preset'], $draft['settings']);
        foreach (['header_id', 'footer_id'] as $slot) {
            if (($draft[$slot] ?? null) !== null && (! is_string($draft[$slot]) || ! Str::isUuid($draft[$slot]))) {
                throw ValidationException::withMessages([$slot => 'Choose an available shared resource.']);
            }
        }

        foreach (['header', 'footer'] as $slot) {
            if (($draft[$slot.'_ref'] ?? null) !== null) {
                try {
                    $reference = PublishedPartReference::from($draft[$slot.'_ref']);
                    if ($reference->resourceId !== ($draft[$slot.'_id'] ?? null)) {
                        throw new \InvalidArgumentException;
                    }
                } catch (\InvalidArgumentException) {
                    throw ValidationException::withMessages([$slot => 'The selected historical resource revision is invalid.']);
                }
            }
        }

        return ['version' => 1, 'style' => $draft['style'], 'preset' => $draft['preset'], 'settings' => $settings, 'header_id' => $draft['header_id'] ?? null, 'footer_id' => $draft['footer_id'] ?? null, 'header_ref' => $draft['header_ref'] ?? null, 'footer_ref' => $draft['footer_ref'] ?? null];
    }

    private function selectedParts(Authenticatable $actor, array $draft, string $ability): array
    {
        $selected = [];
        foreach (['header', 'footer'] as $slot) {
            if (($id = $draft[$slot.'_id']) === null) {
                continue;
            }
            $part = SitePart::query()->findOrFail($id);
            $this->parts->authorize($actor, $ability, $part);
            if ($part->kind !== $slot || $part->archived_at !== null) {
                throw ValidationException::withMessages([$slot => 'Choose an available '.$slot.' resource.']);
            }
            $selected[$slot] = $part;
        }

        return $selected;
    }

    private function scan(Authenticatable $actor, SiteAppearance $state): array
    {
        $draft = $this->normalize($state->draft);

        return $this->withDraftAppearance($actor, $draft, function (array $appearance, array $parts) use ($actor, $state, $draft): array {
            $context = new RenderContext(app(LocaleCatalog::class)->default(), 'preview', layout: $this->runtime->previewLayout($appearance));
            $theme = $this->catalog->get($appearance['style'])->theme($appearance['preset']);
            if (! (app(DesignCatalog::class)->definition($theme)?->available($context) ?? false)) {
                throw ValidationException::withMessages(['appearance' => 'The selected style or its published assets are unavailable.']);
            }
            $partFacts = [];
            foreach ($parts as $slot => $part) {
                if (($draft[$slot.'_ref'] ?? null) !== null) {
                    $partFacts[$slot] = [$part->id, $draft[$slot.'_ref']];
                } else {
                    $this->parts->authorize($actor, 'publish', $part);
                    app(DocumentValidator::class)->validate($part->draft_payload->validationDocument(), true, app(LocaleCatalog::class)->all(), app(SitePartCommands::class)->context());
                    $partFacts[$slot] = [$part->id, $part->write_version, $this->json->digest($part->draft_payload)];
                }
            }
            $bindings = DB::table('site_builder_appearance_pages')->get()->keyBy('page_id');
            $previousRevisions = SiteAppearanceRevision::query()->whereIn('id', $bindings->pluck('revision_id')->filter()->unique()->all())->get()->keyBy('id');
            $eligible = $entries = $facts = $exclusions = [];
            foreach (Page::query()->with('slugs')->orderBy('id')->get() as $page) {
                $binding = $bindings->get($page->id);
                $mode = $binding?->pending_mode ?? $binding?->mode;
                $acceptedRegions = [];
                if (in_array($binding?->mode, AppearanceRuntime::FOLLOW_MODES, true) && ($previous = $previousRevisions->get($binding->revision_id)) !== null
                    && hash_equals($previous->digest, $this->json->digest($previous->payload))) {
                    try {
                        $prior = $this->runtime->forMode($this->runtime->published($previous->payload), $binding->mode);
                        $acceptedRegions = array_values(array_filter(['header', 'footer'], fn (string $slot): bool => $prior[$slot] !== null));
                    } catch (Throwable) {
                        // An invalid old assignment cannot authorize replacing a page-specific region.
                    }
                }
                $conflicts = [];
                $excluded = $mode === 'exclude';
                $blocked = false;
                $assignment = in_array($mode, AppearanceRuntime::FOLLOW_MODES, true) ? $mode : 'follow';
                if ($excluded) {
                    $reason = 'This page uses its own appearance.';
                    if ($binding->pending_mode === 'exclude') {
                        $exclusions[$page->id] = $page;
                        if (($problem = $this->fallbackProblem($page)) !== null) {
                            $reason = $problem;
                            $blocked = true;
                        }
                    }
                } else {
                    $candidate = $this->runtime->forMode($appearance, $assignment);
                    $reason = $this->reason($page, $candidate, $acceptedRegions, $conflicts);
                    if ($reason === null) {
                        $eligible[$page->id] = $assignment;
                    }
                }
                $document = $page->published_content ?? $page->draft_content;
                $facts[] = [$page->id, $page->write_version, $page->layout, $page->status, $binding?->mode, $binding?->pending_mode, $binding?->revision_id, $document === null ? null : $this->json->digest($document), $reason, $conflicts];
                $entries[$page->id] = compact('page', 'reason', 'conflicts', 'excluded', 'blocked', 'assignment');
            }
            $fingerprint = $this->json->digest(['version' => $state->write_version, 'draft' => $draft, 'parts' => $partFacts, 'pages' => $facts]);

            return compact('eligible', 'entries', 'fingerprint', 'exclusions');
        });
    }

    /** Only an explicit selection can replace a conflicting page pin, even after opting back in. */
    private function assignments(Authenticatable $actor, array $report, array $payload, array $approvals): array
    {
        $assignments = $report['eligible'];
        foreach ($approvals as $id => $slots) {
            if ($slots === []) {
                continue;
            }
            $entry = $report['entries'][$id] ?? null;
            if ($entry === null || ! is_array($slots) || ! array_is_list($slots) || count($slots) > 2
                || ! array_all($slots, fn ($slot): bool => in_array($slot, $entry['conflicts'], true))) {
                throw ValidationException::withMessages(['appearance' => 'Review the affected page regions again before publishing.']);
            }
            $page = $entry['page'];
            Gate::forUser($actor)->authorize('view', $page);
            Gate::forUser($actor)->authorize('update', $page);
            $keep = array_values(array_diff($entry['conflicts'], $slots));
            $mode = $keep === [] ? $entry['assignment'] : 'keep-'.$keep[0];
            $candidate = $this->runtime->forMode($payload, $mode);
            if ($this->reason($page, $candidate, ['header', 'footer'], lock: true) !== null) {
                throw ValidationException::withMessages(['appearance' => 'The selected shared regions cannot be combined with this page. Check the page and review again.']);
            }
            $assignments[$id] = $mode;
        }

        return $assignments;
    }

    private function fallbackProblem(Page $page, bool $lock = false): ?string
    {
        if ($page->status !== 'published') {
            return null;
        }
        try {
            app(LayoutRegistry::class)->view($page->layout);
            $document = $page->published_content ?? new Document;
            $context = new RenderContext(app(LocaleCatalog::class)->default(), 'public', $page->id, $page->layout);
            if ($lock) {
                app(CompositionResolver::class)->lockReferences($document, $context);
            }
            app(DocumentValidator::class)->validate($document, true, $page->slugs->pluck('locale')->all(), $context);

            return null;
        } catch (ValidationException|\InvalidArgumentException|ModelNotFoundException) {
            return 'Cannot keep separate. Repair the page’s original layout or shared regions, or choose Follow site style.';
        }
    }

    private function reason(Page $page, array $appearance, array $acceptedRegions = [], array &$conflicts = [], bool $lock = false): ?string
    {
        try {
            $layout = $this->runtime->layout($page->layout, $appearance);
            $document = $page->published_content ?? $page->draft_content ?? new Document;
            foreach (['header', 'footer'] as $slot) {
                $pin = CompositionData::payload($document)?->{$slot} ?? null;
                if ($pin !== null && ($appearance[$slot] ?? null) !== null && ! in_array($slot, $acceptedRegions, true)) {
                    $existing = PublishedPartReference::from($pin);
                    $selected = PublishedPartReference::from($appearance[$slot]);
                    if ($existing->resourceId !== $selected->resourceId || ! hash_equals($existing->digest, $selected->digest)) {
                        $conflicts[] = $slot;
                    }
                }
            }
            if ($conflicts !== []) {
                return count($conflicts) === 1 ? 'A page-specific '.$conflicts[0].' needs review.' : 'The page-specific header and footer both need review.';
            }
            $projected = $this->runtime->project($document, $appearance);
            $locale = app(LocaleCatalog::class)->default();
            $context = new RenderContext($locale, 'preview', $page->id, $layout);
            if ($lock) {
                app(CompositionResolver::class)->lockReferences($projected, $context);
            }
            $diagnostics = app(DocumentValidator::class)->diagnostics($projected, $page->published_content !== null, $page->slugs->pluck('locale')->all(), $context);
            foreach ($diagnostics as $diagnostic) {
                if (! in_array($diagnostic->code, ['unknown_property', 'unconfigured_locale'], true)) {
                    return $diagnostic->message;
                }
            }

            return null;
        } catch (Throwable) {
            return 'This page has a layout, content or shared-region compatibility issue.';
        }
    }

    private function visibleReport(Authenticatable $actor, array $report): array
    {
        $entries = [];
        $protected = false;
        foreach ($report['entries'] as $entry) {
            if (! Gate::forUser($actor)->allows('view', $entry['page'])) {
                $protected = true;

                continue;
            }
            $page = $entry['page'];
            $entries[] = [
                'id' => $page->id, 'title' => $page->title, 'reason' => $entry['reason'],
                'canUpdate' => Gate::forUser($actor)->allows('update', $page),
                'canReplaceRegion' => $entry['conflicts'] !== [], 'conflicts' => $entry['conflicts'],
                'excluded' => $entry['excluded'], 'assignment' => $entry['assignment'],
            ];
        }

        return ['fingerprint' => $report['fingerprint'], 'pages' => $entries, 'protected' => $protected,
            'blocked' => array_any($report['entries'], fn (array $entry): bool => $entry['blocked'])];
    }

    private function authorize(Authenticatable $actor, string $ability): ActorIdentity
    {
        $identity = ActorIdentity::from($actor);
        Gate::forUser($actor)->authorize($ability, SiteAppearance::class);

        return $identity;
    }

    /** Reuse an unambiguous existing pin only when the actor can preview and use it. */
    private function suggestedDefaults(Authenticatable $actor): array
    {
        $draft = $this->defaults();
        $pins = ['header' => [], 'footer' => []];
        foreach (Page::query()->orderBy('id')->get() as $page) {
            if (! Gate::forUser($actor)->allows('view', $page)) {
                continue;
            }
            $document = $page->published_content ?? $page->draft_content;
            if ($document === null) {
                continue;
            }
            foreach (['header', 'footer'] as $slot) {
                try {
                    $value = CompositionData::payload($document)?->{$slot} ?? null;
                    if ($value !== null) {
                        $reference = PublishedPartReference::from($value);
                        $pins[$slot][$this->json->digest($reference)] = $reference;
                    }
                } catch (\InvalidArgumentException) {
                    // An incompatible page remains visible in the publication review.
                }
            }
        }
        foreach ($pins as $slot => $choices) {
            if (count($choices) !== 1) {
                continue;
            }
            $reference = reset($choices);
            $part = SitePart::query()->find($reference->resourceId);
            if ($part === null || $part->kind !== $slot || $part->archived_at !== null || ! Gate::forUser($actor)->allows('view', $part)
                || ! Gate::forUser($actor)->allows('use', $part) || ! Gate::forUser($actor)->allows('preview', $part)) {
                continue;
            }
            try {
                app(CompositionResolver::class)->revision($reference, $slot, $actor, true);
                $draft[$slot.'_id'] = $part->id;
                $draft[$slot.'_ref'] = (array) $reference->jsonSerialize();
            } catch (Throwable) {
                // Leave unavailable historical pins untouched on their original pages.
            }
        }

        return $draft;
    }

    private function syncDraftDependencies(SiteAppearance $state): void
    {
        $draft = $state->draft;
        $document = $this->dependencyDocument(['header' => $draft['header_ref'] ?? null, 'footer' => $draft['footer_ref'] ?? null]);
        app(ContentDependencies::class)->syncDocument('appearance', (string) $state->id, 'draft', (string) $state->write_version, $document);
    }

    private function requireAvailable(): void
    {
        if (! $this->available()) {
            throw ValidationException::withMessages(['appearance' => 'Install the appearance and site-part migrations and a compatible component style first.']);
        }
    }
}
