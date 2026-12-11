<?php

declare(strict_types=1);

namespace App\Factories;

use App\Enums\Availability;
use App\Models\Catalog\Listing;
use Illuminate\Database\Eloquent\Factories\Factory;

final class ListingFactory extends Factory
{
    protected $model = Listing::class;

    public function definition(): array
    {
        return ['name' => bin2hex(random_bytes(6)), 'availability' => Availability::Offline];
    }
}
