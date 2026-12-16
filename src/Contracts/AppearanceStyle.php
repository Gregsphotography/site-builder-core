<?php

declare(strict_types=1);

namespace SiteBuilder\Core\Contracts;

use SiteBuilder\Core\Content\Document;
use SiteBuilder\Core\Design\ThemeIdentity;

/** Trusted application code supplies every style, layout and CSS mapping. */
interface AppearanceStyle
{
    public function id(): string;

    /** @return array<string, string> */
    public function presets(): array;

    /** @return array<string, string> Trusted locally available font-family choices. */
    public function fontOptions(): array;

    public function theme(string $preset): ThemeIdentity;

    /** Return the trusted wrapper to use, or null when a page cannot follow this style. */
    public function layout(?string $existingLayout): ?string;

    /** Validate and normalize editor-supplied, typed settings. */
    public function settings(string $preset, array $settings): array;

    /** Produce CSS declarations using only validated values and trusted mappings. */
    public function declarations(string $preset, array $settings): string;

    /** An editable, non-fictional initial header/footer document. */
    public function starter(string $kind, string $locale): Document;
}
