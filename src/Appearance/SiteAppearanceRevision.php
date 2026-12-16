<?php

declare(strict_types=1);

namespace SiteBuilder\Core\Appearance;

use Illuminate\Database\Eloquent\Model;

final class SiteAppearanceRevision extends Model
{
    protected $table = 'site_builder_appearance_revisions';

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'sequence' => 'integer', 'published_at' => 'immutable_datetime'];
    }
}
