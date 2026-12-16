<?php

declare(strict_types=1);

namespace SiteBuilder\Core\Appearance;

use InvalidArgumentException;
use SiteBuilder\Core\Contracts\AppearanceStyle;

final class AppearanceCatalog
{
    /** @var array<string, AppearanceStyle> */
    private array $styles = [];

    public function register(AppearanceStyle $style): void
    {
        $id = $style->id();
        if (! preg_match('/^[a-z0-9][a-z0-9._-]{0,99}$/D', $id) || isset($this->styles[$id])) {
            throw new InvalidArgumentException('Appearance styles require unique trusted identifiers.');
        }
        $this->styles[$id] = $style;
    }

    public function get(string $id): AppearanceStyle
    {
        return $this->styles[$id] ?? throw new InvalidArgumentException('The registered site appearance style is unavailable.');
    }

    /** @return array<string, AppearanceStyle> */
    public function all(): array
    {
        return $this->styles;
    }
}
