<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Support;

use BackedEnum;
use Brick\Math\BigDecimal;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Sirius\Ui\Table\Column;
use UnitEnum;

final class RecordDisplay
{
    /**
     * @param  array<string,array{label:string,type:string,searchable:bool,sortable:bool,options?:array<int|string,string>,scale?:int}>  $fields
     * @return list<Column>
     */
    public static function columns(Model $model, array $fields, ?string $resourceLabel = null): array
    {
        $columns = [];
        foreach ($fields as $name => $field) {
            if (self::visible($model, $name)) {
                $columns[] = new Column(
                    $name,
                    DisplayLabel::translate($field['label']),
                    searchable: $field['searchable'],
                    sortable: $field['sortable'],
                    format: static fn (mixed $value, Model $record): string => self::visible($record, $name) ? self::format($value, $field) : ''
                );
            }
        }

        $label = $resourceLabel ?? __(class_basename($model));

        return $columns ?: [new Column($model->getKeyName(), $label, format: static fn (): string => $label)];
    }

    /**
     * @param  array<string,array{label:string,type:string,searchable:bool,sortable:bool,options?:array<int|string,string>,scale?:int}>  $fields
     * @return list<array{label:string,value:string}>
     */
    public static function details(Model $record, array $fields): array
    {
        $values = [];
        foreach ($fields as $name => $field) {
            if (self::visible($record, $name)) {
                $values[] = [
                    'label' => DisplayLabel::translate($field['label']),
                    'value' => self::format($record->getAttribute($name), $field),
                ];
            }
        }

        return $values;
    }

    private static function visible(Model $record, string $name): bool
    {
        return !$record->hasCast($name, 'hashed') && !in_array($name, $record->getHidden(), true)
            && ($record->getVisible() === [] || in_array($name, $record->getVisible(), true));
    }

    /** @param array{type:string,options?:array<int|string,string>,scale?:int} $field */
    private static function format(mixed $value, array $field): string
    {
        if ($value === null) {
            return '—';
        }

        if ($value instanceof UnitEnum) {
            $value = $value instanceof BackedEnum ? $value->value : $value->name;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(match ($field['type']) {
                'date' => 'Y-m-d', 'time' => 'H:i:s', default => 'Y-m-d H:i:s',
            });
        }

        if (is_array($value) || is_object($value)) {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if ($field['type'] === 'boolean' || is_bool($value)) {
            return __($value ? 'Yes' : 'No');
        }

        if (isset($field['scale']) && is_numeric($value)) {
            return (string) BigDecimal::of((string) $value)->toScale($field['scale']);
        }

        if ($field['type'] === 'richtext') {
            return html_entity_decode(strip_tags(RichText::clean((string) $value)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return isset($field['options'][(string) $value]) ? DisplayLabel::translate($field['options'][(string) $value]) : (string) $value;
    }
}
