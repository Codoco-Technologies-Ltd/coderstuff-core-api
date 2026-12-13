<?php

namespace App\Modules\Core\Organisation;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use ResourceBundle;

/** A currency or country that ISO knows, as listed in PHP's own locale data. */
final readonly class IsoCode implements ValidationRule
{
    private function __construct(private string $bundle, private string $table, private int $length) {}

    public static function currency(): self
    {
        return new self('ICUDATA-curr', 'Currencies', 3);
    }

    public static function country(): self
    {
        return new self('ICUDATA-region', 'Countries', 2);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $known = is_string($value) && preg_match("/^[A-Z]{{$this->length}}$/", $value) === 1
            && ResourceBundle::create('en', $this->bundle)?->get($this->table)?->get($value) !== null;

        if (! $known) {
            $fail('validation.in')->translate();
        }
    }
}
