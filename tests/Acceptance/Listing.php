<?php

declare(strict_types=1);

namespace App\Models\Catalog;

use App\Enums\Availability;
use App\Factories\ListingFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[UseFactory(ListingFactory::class)]
final class Listing extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = ['availability' => Availability::class];

    public $timestamps = false;
}
