<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Support;

final class DisplayLabel
{
    public static function translate(string $label): string
    {
        $translated = __($label);

        // A custom field label may also be the name of a language file, such as "validation".
        return is_string($translated) ? $translated : $label;
    }
}
