<?php

namespace App\Modules\Core\Forms;

use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Checks what was filled in against the fields a company defined. */
final class FieldSet
{
    public const TYPES = ['text', 'long_text', 'number', 'date', 'datetime', 'select', 'multi_select', 'checkbox', 'file'];

    /**
     * @param  list<array{key: string, label: string, type: string, required?: bool, options?: list<string>, max_files?: int}>  $fields
     * @param  array<mixed>  $input
     * @return array<string, mixed> only what was answered, in one shape per type
     */
    public static function validate(array $fields, array $input, string $at): array
    {
        $unknown = array_diff_key($input, array_column($fields, null, 'key'));

        if ($unknown !== []) {
            $name = $at.'.'.array_key_first($unknown);

            throw ValidationException::withMessages([$name => __('validation.prohibited', ['attribute' => $name])]);
        }

        $rules = [$at => ['array']];
        $labels = [];

        foreach ($fields as $field) {
            $name = "{$at}.{$field['key']}";
            $labels[$name] = $field['label'];
            $required = $field['required'] ?? false;
            $rules[$name] = [$required ? 'required' : 'nullable', ...match ($field['type']) {
                'text' => ['string', 'max:1000'],
                'long_text' => ['string', 'max:10000'],
                'number' => [fn (string $attribute, mixed $value, Closure $fail) => is_int($value) || (is_float($value) && is_finite($value))
                    ? null : $fail('validation.numeric')->translate()],
                'date' => ['date_format:Y-m-d'],
                'datetime' => ['date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:s\Z'],
                'select' => ['string', Rule::in($field['options'] ?? [])],
                'multi_select' => ['array', 'list'],
                // A required box is one that has to be ticked.
                'checkbox' => ['boolean', ...($required ? ['accepted'] : [])],
                'file' => ['array', 'list', 'max:'.($field['max_files'] ?? 1)],
                default => ['prohibited'],
            }];

            if ($field['type'] === 'multi_select') {
                $rules["{$name}.*"] = ['string', 'distinct', Rule::in($field['options'] ?? [])];
            }
            if ($field['type'] === 'file') {
                $rules["{$name}.*"] = ['uuid', 'distinct'];
            }
        }

        $checked = Validator::make([$at => $input], $rules, [], $labels)->validate()[$at] ?? [];
        $values = [];

        foreach ($fields as $field) {
            $value = $checked[$field['key']] ?? null;

            if ($value === null || $value === []) {
                continue;
            }
            $values[$field['key']] = match ($field['type']) {
                'checkbox' => (bool) $value,
                // Times are kept in UTC.
                'datetime' => Carbon::parse($value)->utc()->toIso8601ZuluString(),
                default => $value,
            };
        }

        return $values;
    }
}
