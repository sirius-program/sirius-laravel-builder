<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Support;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use RuntimeException;

final class WriteValue
{
    public static function check(Closure $normalize): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($normalize): void {
            try {
                $normalize->__invoke($value);
            } catch (InvalidArgumentException) {
                $fail->__invoke('validation.regex')->translate();
            }
        };
    }

    public static function password(Model $model, string $column, string $plain): string
    {
        if ($model->hasCast($column, 'hashed') || $model->hasSetMutator($column) || $model->hasAttributeSetMutator($column)) {
            return $plain;
        }

        return Hash::make($plain);
    }

    public static function verifyPassword(Model $model, string $column, string $plain): void
    {
        if (!Hash::check($plain, $model->getAttributes()[$column] ?? null)) {
            throw new RuntimeException(__('The password setter must store a compatible hash.'));
        }
    }
}
