<?php

namespace App\Support\PublicContent;

final class Decimal
{
    public static function value(mixed $value, bool $positive = false): string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (! is_string($value) || ! preg_match($positive ? '/^[1-9][0-9]{0,19}$/D' : '/^(0|[1-9][0-9]{0,19})$/D', $value)
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0)) {
            throw new \InvalidArgumentException('invalid_decimal');
        }

        return $value;
    }

    public static function nullable(mixed $value): ?string
    {
        return $value === null ? null : self::value($value);
    }

    public static function integer(mixed $value): int
    {
        if (is_int($value) && $value >= -9007199254740991 && $value <= 9007199254740991) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?(0|[1-9][0-9]{0,15})$/D', $value)
            && strlen(ltrim($value, '-')) <= 16 && strcmp(str_pad(ltrim($value, '-'), 16, '0', STR_PAD_LEFT), '9007199254740991') <= 0) {
            return (int) $value;
        }
        throw new \InvalidArgumentException('invalid_integer');
    }
}
