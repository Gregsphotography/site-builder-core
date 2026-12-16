<?php

declare(strict_types=1);

namespace SiteBuilder\Core\Appearance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use SiteBuilder\Core\Composition\CompositionData;
use SiteBuilder\Core\Composition\PublishedPartReference;
use SiteBuilder\Core\Content\CanonicalJson;
use SiteBuilder\Core\Content\Document;
use SiteBuilder\Core\Content\JsonObject;
use SiteBuilder\Core\Design\DesignData;
use SiteBuilder\Core\Models\Page;
use SiteBuilder\Core\Rendering\LayoutRegistry;
use SiteBuilder\Core\Rendering\RenderFeatureRegistry;
use stdClass;

/** Request-scoped appearance resolution; existing documents are never rewritten for rendering. */
final class AppearanceRuntime
{
    public const FOLLOW_MODES = ['follow', 'keep-header', 'keep-footer'];

    private ?bool $available = null;

    public function __construct(private AppearanceCatalog $catalog, private CanonicalJson $json) {}

    public function available(): bool
    {
        return $this->available ??= Schema::hasTable('site_builder_appearances')
            && Schema::hasTable('site_builder_appearance_revisions')
            && Schema::hasTable('site_builder_appearance_pages')
            && Schema::hasTable('site_builder_site_parts')
            && Schema::hasTable('site_builder_site_part_revisions')
            && Schema::hasTable('site_builder_content_dependencies');
    }

    public function clearAvailability(): void
    {
        $this->available = null;
    }

    public function forPage(Page $page): ?array
    {
        if (! $page->exists || ! Schema::hasTable('site_builder_appearance_pages')) {
            return null;
        }
        $binding = DB::table('site_builder_appearance_pages')->where('page_id', $page->id)->first();
        if ($binding === null) {
            return null;
        }
        if (in_array($binding->mode, ['exclude', 'legacy'], true)) {
            return null;
        }
        if ($binding->revision_id === null) {
            throw new InvalidArgumentException('The assigned site appearance revision is missing.');
        }
        if (! $this->available()) {
            throw new InvalidArgumentException('Required site appearance storage is unavailable.');
        }
        $revision = SiteAppearanceRevision::query()->find($binding->revision_id);
        if ($revision === null || ! hash_equals($revision->digest, $this->json->digest($revision->payload))) {
            throw new InvalidArgumentException('The assigned site appearance revision is unavailable.');
        }

        return $this->forMode($this->published($revision->payload), $binding->mode);
    }

    /** Leave a page-specific pin in place when only the other shared region was accepted. */
    public function forMode(array $appearance, string $mode): array
    {
        return match ($mode) {
            'follow' => $appearance,
            'keep-header' => array_replace($appearance, ['header' => null]),
            'keep-footer' => array_replace($appearance, ['footer' => null]),
            default => throw new InvalidArgumentException('The page appearance assignment has an unsupported mode.'),
        };
    }

    public function previewForPage(Page $page, array $candidate): array
    {
        if (! $page->exists) {
            return $candidate;
        }
        $binding = DB::table('site_builder_appearance_pages')->where('page_id', $page->id)->first();
        $mode = $binding?->pending_mode ?? $binding?->mode;

        return in_array($mode, self::FOLLOW_MODES, true) ? $this->forMode($candidate, $mode) : $candidate;
    }

    public function published(array $value): array
    {
        if (array_diff(array_keys($value), ['version', 'style', 'preset', 'settings', 'header', 'footer']) !== []
            || ($value['version'] ?? null) !== 1 || ! is_string($value['style'] ?? null) || ! is_string($value['preset'] ?? null)
            || ! is_array($value['settings'] ?? null)) {
            throw new InvalidArgumentException('The published appearance has an unsupported format.');
        }
        $style = $this->catalog->get($value['style']);
        $style->theme($value['preset']);
        $settings = $style->settings($value['preset'], $value['settings']);
        foreach (['header', 'footer'] as $slot) {
            if (($value[$slot] ?? null) !== null) {
                PublishedPartReference::from($value[$slot]);
            }
        }

        return ['version' => 1, 'style' => $value['style'], 'preset' => $value['preset'], 'settings' => $settings, 'header' => $value['header'] ?? null, 'footer' => $value['footer'] ?? null];
    }

    public function layout(?string $existing, array $appearance): string
    {
        return $this->catalog->get($appearance['style'])->layout($existing)
            ?? throw new InvalidArgumentException('The existing page layout cannot follow this site appearance.');
    }

    public function previewLayout(array $appearance): string
    {
        $style = $this->catalog->get($appearance['style']);
        $configured = $style->layout(config('site-builder.site_parts.preview_layout'));
        if ($configured !== null) {
            return $configured;
        }
        foreach (app(LayoutRegistry::class)->keys() as $key) {
            if (($layout = $style->layout($key)) !== null) {
                return $layout;
            }
        }

        throw new InvalidArgumentException('No compatible appearance preview layout is registered.');
    }

    public function declarations(array $appearance): string
    {
        return $this->catalog->get($appearance['style'])->declarations($appearance['preset'], $appearance['settings']);
    }

    /** Apply a site theme and region pins to a temporary rendering document only. */
    public function project(Document $document, array $appearance): Document
    {
        if (app(RenderFeatureRegistry::class)->readOnly($document)) {
            throw new InvalidArgumentException('The page has unavailable rendering requirements.');
        }
        $extensions = $document->extensions->toObject();
        $envelope = $extensions->{'site-builder.render'} ?? (object) ['version' => 1];
        if (! $envelope instanceof stdClass || ($envelope->version ?? null) !== 1) {
            throw new InvalidArgumentException('The page render envelope is unavailable.');
        }
        $design = $envelope->design ?? (object) ['version' => 1, 'base' => new stdClass, 'responsive' => new stdClass];
        if (isset($envelope->design) && ! DesignData::shape($design, false)) {
            throw new InvalidArgumentException('The page design cannot be safely inherited.');
        }
        $design->theme = (object) $this->catalog->get($appearance['style'])->theme($appearance['preset'])->toArray();
        $envelope->design = $design;
        $composition = $envelope->composition ?? (object) ['version' => 1];
        if (! $composition instanceof stdClass || ! CompositionData::shape($composition)) {
            throw new InvalidArgumentException('The page composition cannot be safely inherited.');
        }
        foreach (['header', 'footer'] as $slot) {
            if (($appearance[$slot] ?? null) !== null) {
                $composition->{$slot} = PublishedPartReference::from($appearance[$slot])->jsonSerialize();
            }
        }
        $envelope->composition = $composition;
        $extensions->{'site-builder.render'} = $envelope;

        return new Document($document->nodes, new JsonObject($extensions));
    }
}
