<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Inference;

use InvalidArgumentException;
use Sirius\LaravelBuilder\Definitions\ColumnDefinition;

final class NumberNormalizer
{
    public function normalize(mixed $value, ColumnDefinition $column, string $driver = 'unknown'): string
    {
        return self::number($value, $column->type, $column->nativeType, $column->unsigned, $column->precision, $column->scale, $driver);
    }

    public static function number(mixed $value, string $type, string $nativeType, bool $unsigned, ?int $precision, ?int $scale, string $driver): string
    {
        if (!is_int($value) && !is_string($value)) {
            throw new InvalidArgumentException('Use an exact numeric string, never floating-point currency.');
        }

        $value = (string) $value;
        if (!preg_match('/^(-?)([0-9]+)(?:\.([0-9]+))?$/D', $value, $parts)) {
            throw new InvalidArgumentException('Use canonical digits without grouping separators or exponent notation.');
        }

        $whole = ltrim($parts[2], '0') ?: '0';
        $fraction = $parts[3] ?? '';
        $negative = $parts[1] === '-' && ($whole !== '0' || trim($fraction, '0') !== '');
        if ($negative && $unsigned) {
            throw new InvalidArgumentException('Unsigned values cannot be negative.');
        }

        if ($type === 'integer') {
            if ($fraction !== '') {
                throw new InvalidArgumentException('An integer cannot contain fractional digits.');
            }

            $native = strtolower($nativeType);
            $bits = match (true) {
                $driver === 'sqlite'                                             => 64,
                str_contains($native, 'tinyint')                                 => 8,
                str_contains($native, 'smallint'), str_contains($native, 'int2') => 16,
                str_contains($native, 'mediumint')                               => 24,
                str_contains($native, 'bigint'), str_contains($native, 'int8')   => 64,
                default                                                          => 32,
            };

            $bounds = [8 => ['127', '128', '255'], 16 => ['32767', '32768', '65535'], 24 => ['8388607', '8388608', '16777215'], 32 => ['2147483647', '2147483648', '4294967295'], 64 => ['9223372036854775807', '9223372036854775808', '18446744073709551615']];
            $limit = $bounds[$bits][$unsigned ? 2 : ($negative ? 1 : 0)];
            if (strlen($whole) > strlen($limit) || (strlen($whole) === strlen($limit) && strcmp($whole, $limit) > 0)) {
                throw new InvalidArgumentException('Integer is outside the native column range.');
            }
        } elseif ($type === 'decimal') {
            if ($scale !== null && ($scale < 0 || ($precision !== null && $scale > $precision))) {
                throw new InvalidArgumentException('This decimal precision/scale requires an explicit custom mapping.');
            }

            if ($scale !== null && strlen($fraction) > $scale) {
                throw new InvalidArgumentException('Value exceeds decimal scale; rounding is not automatic.');
            }

            if ($precision !== null && $scale !== null && strlen(ltrim($whole, '0')) > $precision - $scale) {
                throw new InvalidArgumentException('Value exceeds decimal precision.');
            }

            if ($scale !== null) {
                $fraction = str_pad($fraction, $scale, '0');
            }
        }

        return ($negative ? '-' : '') . $whole . ($fraction === '' ? '' : '.' . $fraction);
    }
}
