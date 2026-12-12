<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidIpOrCidr implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::isValid(trim($value))) {
            $fail('The :attribute must be an IP address or CIDR range (for example 203.0.113.5 or 203.0.113.0/24).');
        }
    }

    public static function isValid(string $value): bool
    {
        $value = trim($value);

        if ($value === '') {
            return false;
        }

        if (! str_contains($value, '/')) {
            return filter_var($value, FILTER_VALIDATE_IP) !== false;
        }

        [$subnet, $prefix] = explode('/', $value, 2);

        if (filter_var($subnet, FILTER_VALIDATE_IP) === false || ! ctype_digit($prefix)) {
            return false;
        }

        $maxBits = str_contains($subnet, ':') ? 128 : 32;

        return (int) $prefix <= $maxBits;
    }
}
