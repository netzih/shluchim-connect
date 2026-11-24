<?php

namespace App\Support;

/**
 * Minimal phone number normalization for North American and international numbers.
 */
class PhoneNumber
{
    /**
     * Converts "212-555-0123", "(212) 555 0123" or "+1 212 555 0123" to "+12125550123". Returns null if it can't.
     */
    public static function toE164(?string $input, string $defaultCountryCode = '1'): ?string
    {
        if ($input === null || trim($input) === '') {
            return null;
        }

        $hasPlus = str_starts_with(trim($input), '+');
        $digits = preg_replace('/\D+/', '', $input);

        if ($hasPlus) {
            return strlen($digits) >= 8 && strlen($digits) <= 15 ? "+{$digits}" : null;
        }

        if ($defaultCountryCode === '1') {
            if (strlen($digits) === 10) {
                return "+1{$digits}";
            }

            if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
                return "+{$digits}";
            }

            return null;
        }

        return strlen($digits) >= 6 ? "+{$defaultCountryCode}{$digits}" : null;
    }

    /**
     * Formats "+12125550123" as "(212) 555-0123"; other countries are left in E.164.
     */
    public static function display(?string $e164): string
    {
        if ($e164 && preg_match('/^\+1(\d{3})(\d{3})(\d{4})$/', $e164, $m)) {
            return "({$m[1]}) {$m[2]}-{$m[3]}";
        }

        return (string) $e164;
    }

    /**
     * "(212) 555-0199 — Main line" when the account gave the number its own name, otherwise just the number.
     */
    public static function labelWithName(string $e164, ?string $name): string
    {
        $display = self::display($e164);
        $nameDigits = preg_replace('/\D/', '', (string) $name);
        $numberDigits = preg_replace('/\D/', '', $e164);
        $hasOwnName = filled($name) && $nameDigits !== $numberDigits && $nameDigits !== substr($numberDigits, 1);

        return $hasOwnName ? "{$display} — {$name}" : $display;
    }

    /**
     * Whether staff may call this number: US and Canada only, never premium-rate 900 numbers,
     * so a stolen login can't run up international or premium charges.
     */
    public static function isCallable(?string $e164): bool
    {
        return $e164 !== null
            && preg_match('/^\+1[2-9]\d{2}[2-9]\d{6}$/', $e164) === 1
            && ! str_starts_with($e164, '+1900');
    }
}
