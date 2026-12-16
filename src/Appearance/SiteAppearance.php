<?php

declare(strict_types=1);

namespace SiteBuilder\Core\Appearance;

use Illuminate\Database\Eloquent\Model;

final class SiteAppearance extends Model
{
    protected $table = 'site_builder_appearances';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['draft' => 'array', 'write_version' => 'integer'];
    }
}
