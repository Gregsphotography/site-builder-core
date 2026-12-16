<?php

declare(strict_types=1);

namespace SiteBuilder\Core\Appearance;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use SiteBuilder\Core\Composition\PublishedPartReference;
use SiteBuilder\Core\Content\CanonicalJson;
use SiteBuilder\Core\Exchange\ExchangeSchema;
use SiteBuilder\Core\Exchange\Snapshot;
use SiteBuilder\Core\SiteParts\ContentDependencies;
use Throwable;

/** Opt-in, identity-preserving backup of appearance state and immutable region pins. */
final class AppearanceExchange
{
    public static function register(ExchangeSchema $schema): void
    {
        $schema->register('appearance_revisions', 'site_builder_appearance_revisions', ['id', 'sequence', 'payload', 'digest', 'created_by', 'created_by_type', 'published_at'], ['payload'], ['sequence'], [['sequence']], 'uuid');
        $schema->register('appearances', 'site_builder_appearances', ['id', 'draft', 'write_version', 'current_revision_id', 'created_at', 'updated_at'], ['draft'], ['id', 'write_version']);
        $schema->register('appearance_pages', 'site_builder_appearance_pages', ['id', 'page_id', 'mode', 'pending_mode', 'revision_id', 'created_at', 'updated_at'], [], ['id', 'page_id'], [['page_id']]);
        $schema->inspectUsing(fn (Snapshot $snapshot): array => self::inspect($snapshot));
        $schema->afterRowsUsing(function (Snapshot $snapshot, Connection $target): void {
            $name = $target->getName();
            if (! is_string($name) || $name === '' || DB::connection($name) !== $target) {
                throw new \InvalidArgumentException('Appearance import requires the exact registered destination connection.');
            }
            DB::usingConnection($name, function () use ($snapshot): void {
                $manager = app(AppearanceManager::class);
                $dependencies = app(ContentDependencies::class);
                foreach ($snapshot->tables()['appearance_revisions'] ?? [] as $row) {
                    $dependencies->syncDocument('appearance-revision', $row['id'], 'published', (string) $row['sequence'], $manager->dependencyDocument(json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR)));
                }
                foreach ($snapshot->tables()['appearances'] ?? [] as $row) {
                    $draft = json_decode($row['draft'], true, flags: JSON_THROW_ON_ERROR);
                    $dependencies->syncDocument('appearance', (string) $row['id'], 'draft', (string) $row['write_version'], $manager->dependencyDocument(['header' => $draft['header_ref'] ?? null, 'footer' => $draft['footer_ref'] ?? null]));
                }
            });
        });
    }

    private static function inspect(Snapshot $snapshot): array
    {
        $tables = $snapshot->tables();
        $parts = array_column($tables['site_parts'] ?? [], null, 'id');
        $partRevisions = array_column($tables['site_part_revisions'] ?? [], null, 'id');
        $revisions = array_column($tables['appearance_revisions'] ?? [], null, 'id');
        $pages = array_map('strval', array_column($tables['pages'] ?? [], 'id'));
        $diagnostics = [];
        $issue = function (string $path, string $message) use (&$diagnostics): void {
            $diagnostics[] = ['severity' => 'error', 'code' => 'invalid_appearance_graph', 'path' => $path, 'message' => $message];
        };
        if (count($tables['appearances'] ?? []) > 1 || (($revisions !== [] || ($tables['appearance_pages'] ?? []) !== []) && count($tables['appearances'] ?? []) !== 1)) {
            $issue('/tables/appearances', 'The appearance graph needs exactly one included site state.');
        }
        $checkReference = function (mixed $value, string $slot, string $path) use ($parts, $partRevisions, $issue): void {
            if ($value === null) {
                return;
            }
            try {
                $ref = PublishedPartReference::from($value);
                $part = $parts[$ref->resourceId] ?? null;
                $revision = $partRevisions[$ref->revisionId] ?? null;
                if ($part === null || $revision === null || $part['kind'] !== $slot || $revision['kind'] !== $slot || $revision['resource_id'] !== $ref->resourceId || ! hash_equals((string) $revision['digest'], $ref->digest) || $revision['withdrawn_at'] !== null) {
                    $issue($path, 'The exact shared resource and immutable revision must be included and available.');
                }
            } catch (Throwable) {
                $issue($path, 'The shared resource reference is malformed.');
            }
        };
        foreach ($revisions as $id => $row) {
            $path = '/tables/appearance_revisions/'.$id;
            try {
                $payload = json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($payload) || ! hash_equals((string) $row['digest'], app(CanonicalJson::class)->digest($payload))) {
                    throw new \InvalidArgumentException;
                }
                $payload = app(AppearanceRuntime::class)->published($payload);
                foreach (['header', 'footer'] as $slot) {
                    $checkReference($payload[$slot], $slot, $path.'/'.$slot);
                }
            } catch (Throwable) {
                $issue($path, 'The immutable appearance payload, digest or registered style is invalid.');
            }
        }
        foreach ($tables['appearances'] ?? [] as $row) {
            $path = '/tables/appearances/'.$row['id'];
            if ((string) $row['id'] !== '1' || ($row['current_revision_id'] !== null && ! isset($revisions[$row['current_revision_id']]))) {
                $issue($path, 'The site appearance and its current revision must be included.');
            }
            try {
                $draft = app(AppearanceManager::class)->validateDraft(json_decode($row['draft'], true, flags: JSON_THROW_ON_ERROR));
                foreach (['header', 'footer'] as $slot) {
                    $part = $draft[$slot.'_id'] === null ? null : ($parts[$draft[$slot.'_id']] ?? null);
                    if ($draft[$slot.'_id'] !== null && ($part === null || $part['kind'] !== $slot)) {
                        $issue($path.'/'.$slot, 'The selected shared resource must be included with the correct kind.');
                    }
                    $checkReference($draft[$slot.'_ref'], $slot, $path.'/'.$slot.'_ref');
                }
            } catch (Throwable) {
                $issue($path, 'The appearance draft is invalid or its style is unavailable.');
            }
        }
        foreach ($tables['appearance_pages'] ?? [] as $row) {
            $path = '/tables/appearance_pages/'.$row['id'];
            $following = in_array($row['mode'], AppearanceRuntime::FOLLOW_MODES, true);
            if (! in_array((string) $row['page_id'], $pages, true) || (! $following && ! in_array($row['mode'], ['exclude', 'legacy'], true))
                || ! in_array($row['pending_mode'], [null, 'follow', 'exclude'], true)
                || ($following ? ! isset($revisions[$row['revision_id'] ?? '']) : $row['revision_id'] !== null)) {
                $issue($path, 'Each appearance assignment needs its included page, valid mode and exact published revision.');
            }
        }

        return ['diagnostics' => $diagnostics, 'metrics' => ['appearance_revisions' => count($revisions), 'appearance_assignments' => count($tables['appearance_pages'] ?? [])]];
    }
}
