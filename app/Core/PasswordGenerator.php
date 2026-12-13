<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Cryptographically secure random initial/temporary password generator.
 * Excludes visually ambiguous characters (0, O, o, 1, l, I).
 */
final class PasswordGenerator
{
    private const UPPER = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    private const LOWER = 'abcdefghjkmnpqrstuvwxyz';
    private const DIGITS = '23456789';
    private const ALPHABET = self::UPPER . self::LOWER . self::DIGITS;

    public static function generate(int $length = 8): string
    {
        $length = max(8, $length);

        $chars = [
            self::UPPER[random_int(0, strlen(self::UPPER) - 1)],
            self::LOWER[random_int(0, strlen(self::LOWER) - 1)],
            self::DIGITS[random_int(0, strlen(self::DIGITS) - 1)],
        ];

        $alphabetLen = strlen(self::ALPHABET);
        for ($i = count($chars); $i < $length; $i++) {
            $chars[] = self::ALPHABET[random_int(0, $alphabetLen - 1)];
        }

        // Fisher-Yates shuffle using CSPRNG random_int
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            $tmp = $chars[$i];
            $chars[$i] = $chars[$j];
            $chars[$j] = $tmp;
        }

        return implode('', $chars);
    }
}
