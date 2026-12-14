<?php

namespace App\Modules\Core\Approvals;

use Brick\Math\BigDecimal;

/** When a pipeline takes a request: every condition must hold for what the module says about it. */
final class Conditions
{
    public const OPERATORS = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'in'];

    /**
     * @param  list<array{field: string, op: string, value: mixed}>  $conditions
     * @param  array<string, mixed>  $facts
     */
    public static function match(array $conditions, array $facts): bool
    {
        return array_all($conditions, function (array $condition) use ($facts): bool {
            // What a request does not say never matches, not even "is not".
            if (! isset($facts[$condition['field']])) {
                return false;
            }

            $fact = $facts[$condition['field']];
            $value = $condition['value'];

            return match ($condition['op']) {
                'eq' => self::same($fact, $value),
                'neq' => ! self::same($fact, $value),
                'in' => is_array($value) && array_any($value, fn (mixed $one): bool => self::same($fact, $one)),
                default => self::ordered($fact, $condition['op'], $value),
            };
        });
    }

    private static function same(mixed $fact, mixed $value): bool
    {
        $numbers = self::compare($fact, $value);

        return $numbers === null ? self::text($fact) === self::text($value) : $numbers === 0;
    }

    private static function ordered(mixed $fact, string $op, mixed $value): bool
    {
        $numbers = self::compare($fact, $value);

        return $numbers !== null && match ($op) {
            'gt' => $numbers > 0,
            'gte' => $numbers >= 0,
            'lt' => $numbers < 0,
            'lte' => $numbers <= 0,
            default => false,
        };
    }

    public static function isNumber(mixed $value): bool
    {
        return (is_int($value) || is_float($value) || is_string($value)) && preg_match('/^-?\d+(\.\d+)?$/', (string) $value) === 1;
    }

    /** As exact decimals, so money compares as written. Null when either is not a plain number. */
    private static function compare(mixed $left, mixed $right): ?int
    {
        return self::isNumber($left) && self::isNumber($right) ? BigDecimal::of((string) $left)->compareTo(BigDecimal::of((string) $right)) : null;
    }

    private static function text(mixed $value): ?string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => null,
        };
    }
}
