<?php

declare(strict_types=1);

final class PasswordPolicy
{
    public const MINIMUM_CHARACTERS = 12;
    public const MAXIMUM_CHARACTERS = 72;
    public const MAXIMUM_BYTES = 72;

    public static function validate(string $password): ?string
    {
        if (preg_match('//u', $password) !== 1) {
            return 'Password must contain valid UTF-8 text.';
        }

        $length = self::characterLength($password);
        if (
            $length < self::MINIMUM_CHARACTERS
            || $length > self::MAXIMUM_CHARACTERS
            || strlen($password) > self::MAXIMUM_BYTES
        ) {
            return 'Password must be 12–72 characters and no more than 72 UTF-8 bytes.';
        }

        return null;
    }

    public static function characterLength(string $value): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }

        $result = preg_match_all('/./us', $value, $matches);

        return $result === false ? 0 : $result;
    }
}
