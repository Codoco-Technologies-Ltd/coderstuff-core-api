<?php

namespace App\Modules\Core\Access;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use RuntimeException;

/**
 * Turns a Cerbos query plan into SQL. SQL's NULL behaves like the error a check meets on a missing attribute, so the
 * two agree. Anything not understood throws: a filter is never dropped or guessed.
 *
 * @phpstan-type Operand array{expression?: array{operator: string, operands: list<array<string, mixed>>}, variable?: string, value?: mixed}
 */
class QueryPlan
{
    private const COMPARISONS = ['eq' => '=', 'ne' => '<>', 'lt' => '<', 'le' => '<=', 'gt' => '>', 'ge' => '>='];

    /** The same comparison with its sides swapped. */
    private const SWAPPED = ['eq' => 'eq', 'ne' => 'ne', 'lt' => 'gt', 'le' => 'ge', 'gt' => 'lt', 'ge' => 'le'];

    /**
     * @param  array<string, mixed>  $filter  the plan's `filter`
     * @param  array<string, string>  $columns  record attribute => column
     */
    public static function apply(Builder $query, array $filter, array $columns): void
    {
        match ($filter['kind'] ?? null) {
            'KIND_ALWAYS_ALLOWED' => null,
            'KIND_ALWAYS_DENIED' => $query->whereRaw('false'),
            'KIND_CONDITIONAL' => $query->where(function (Builder $group) use ($filter, $columns): void {
                /** @var Operand $condition */
                $condition = $filter['condition'] ?? [];
                self::add($group, $condition, $columns);
            }),
            default => throw new RuntimeException('Unknown kind of permission filter.'),
        };
    }

    /**
     * @param  Operand  $node
     * @param  array<string, string>  $columns
     */
    private static function add(Builder $query, array $node, array $columns, string $boolean = 'and'): void
    {
        if (isset($node['variable'])) {
            self::where($query, self::column($query, $node, $columns).' = true', [], $boolean);

            return;
        }

        if (is_bool($node['value'] ?? null)) {
            $query->whereRaw($node['value'] ? 'true' : 'false', [], $boolean);

            return;
        }

        $operator = $node['expression']['operator'] ?? '';
        /** @var list<Operand> $operands */
        $operands = $node['expression']['operands'] ?? [];

        if (($operator === 'and' || $operator === 'or') && $operands !== []) {
            $query->where(function (Builder $group) use ($operands, $columns, $operator): void {
                foreach ($operands as $operand) {
                    self::add($group, $operand, $columns, $operator);
                }
            }, null, null, $boolean);
        } elseif ($operator === 'not' && count($operands) === 1) {
            $query->whereNot(fn (Builder $group) => self::add($group, $operands[0], $columns), null, null, $boolean);
        } elseif ($operator === 'has' && count($operands) === 1) {
            self::where($query, self::column($query, $operands[0], $columns).' is not null', [], $boolean);
        } elseif ($operator === 'in' && count($operands) === 2 && is_array($operands[1]['value'] ?? null)) {
            self::addIn($query, self::column($query, $operands[0], $columns), array_values($operands[1]['value']), $boolean);
        } elseif (isset(self::COMPARISONS[$operator]) && count($operands) === 2) {
            self::compare($query, $operator, $operands, $columns, $boolean);
        } else {
            throw new RuntimeException("Cannot turn the permission filter '{$operator}' into SQL.");
        }
    }

    /**
     * Raw SQL holding only column names from the caller's own map, quoted, and placeholders: every value is bound.
     *
     * @param  list<mixed>  $bindings
     */
    private static function where(Builder $query, string $sql, array $bindings, string $boolean): void
    {
        // @phpstan-ignore argument.type (the analyser only trusts literal strings)
        $query->whereRaw(new Expression($sql), $bindings, $boolean);
    }

    /** @param  list<mixed>  $values */
    private static function addIn(Builder $query, string $column, array $values, string $boolean): void
    {
        $values === []
            // Never true, yet still unknown for a missing value.
            ? self::where($query, "{$column} <> {$column}", [], $boolean)
            : self::where($query, "{$column} in (".implode(', ', array_fill(0, count($values), '?')).')', $values, $boolean);
    }

    /**
     * @param  list<Operand>  $operands  one column and one value
     * @param  array<string, string>  $columns
     */
    private static function compare(Builder $query, string $operator, array $operands, array $columns, string $boolean): void
    {
        [$left, $right] = $operands;

        if (! isset($left['variable'])) {
            [$left, $right, $operator] = [$right, $left, self::SWAPPED[$operator]];
        }

        $value = array_key_exists('value', $right) ? $right['value'] : throw new RuntimeException('Cannot compare two columns.');

        if ($value !== null && ! is_scalar($value)) {
            throw new RuntimeException('Cannot compare with a list or an object.');
        }

        $sql = self::column($query, $left, $columns).' '.self::COMPARISONS[$operator];

        // Booleans are written out: a bound one reaches PostgreSQL as a number.
        is_bool($value)
            ? self::where($query, $sql.($value ? ' true' : ' false'), [], $boolean)
            : self::where($query, "{$sql} ?", [$value], $boolean);
    }

    /**
     * @param  Operand  $node
     * @param  array<string, string>  $columns
     */
    private static function column(Builder $query, array $node, array $columns): string
    {
        $attribute = (string) preg_replace('/^request\.resource\.(attr\.)?/', '', $node['variable'] ?? '');

        return $query->getGrammar()->wrap($columns[$attribute] ?? throw new RuntimeException("No column for the permission attribute '{$attribute}'."));
    }
}
