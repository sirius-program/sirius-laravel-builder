<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class ListedEntry extends Model
{
    use SoftDeletes;

    public $timestamps = false;

    protected $hidden = ['internal'];

    protected $casts = ['price' => 'decimal:2', 'secret' => 'hashed'];

    protected static function booted(): void
    {
        self::addGlobalScope('listed', static fn (Builder $query) => $query->where('listed', true));
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}
