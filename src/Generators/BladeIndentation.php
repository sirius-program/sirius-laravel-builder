<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Generators;

final class BladeIndentation
{
    public static function apply(string $blade, string $indentation): string
    {
        return implode("\n", array_map(
            static fn (string $line): string => trim($line) === '' ? '' : $indentation . $line,
            explode("\n", $blade),
        ));
    }
}
