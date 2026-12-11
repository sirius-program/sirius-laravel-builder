<?php

declare(strict_types=1);

namespace App\Models\Catalog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class Product extends Model
{
    use SoftDeletes;

    protected $connection = 'catalog';

    protected $primaryKey = 'product_key';

    protected $guarded = [];

    public $timestamps = false;
}
