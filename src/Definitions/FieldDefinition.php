<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Definitions;

use InvalidArgumentException;

final readonly class FieldDefinition
{
    /** @param list<string> $rules */
    public function __construct(
        public string $column,
        public string $label,
        public FieldType $type,
        public array $rules = [],
        public bool $writable = true,
        public ?string $endpoint = null,
        public ?EnumDefinition $enum = null,
        public ?string $control = null,
    ) {
        if ($control !== null && !in_array($control, self::controlChoices($type, $enum), true)) {
            throw new InvalidArgumentException('Unsupported control for this field.');
        }

        if ($column === '' || $label === '') {
            throw new InvalidArgumentException('Field column and label must not be empty.');
        }
        if (($endpoint !== null || $enum instanceof EnumDefinition) && $type !== FieldType::Select) {
            throw new InvalidArgumentException('Only select fields can declare an endpoint or enum.');
        }
        if ($endpoint === '' || ($endpoint !== null && $enum instanceof EnumDefinition)) {
            throw new InvalidArgumentException('Use null for an absent endpoint; choose either endpoint or enum.');
        }
    }

    /** @return list<string> */
    public static function controlChoices(FieldType $type, ?EnumDefinition $enum): array
    {
        if ($type === FieldType::Boolean) {
            return ['checkbox', 'switch', 'radio'];
        }

        return $enum instanceof EnumDefinition ? ['select', 'radio'] : [];
    }
}
