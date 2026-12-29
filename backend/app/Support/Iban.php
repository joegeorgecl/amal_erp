<?php

namespace App\Support;

/** Bank account numbers used in the Gulf, Europe and elsewhere. The two digits after the country are a check on the rest. */
class Iban
{
    private const LENGTHS = ['SA' => 24, 'AE' => 23, 'OM' => 23, 'BH' => 22, 'KW' => 30, 'QA' => 29, 'JO' => 30, 'EG' => 29];

    public static function clean(string $text): string
    {
        return strtoupper(preg_replace('/[\s-]+/', '', $text));
    }

    public static function valid(string $iban): bool
    {
        if (! preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban) || strlen($iban) !== (self::LENGTHS[substr($iban, 0, 2)] ?? strlen($iban))) {
            return false;
        }
        $rest = 0;
        foreach (str_split(substr($iban, 4).substr($iban, 0, 4)) as $c) {
            foreach (str_split(ctype_alpha($c) ? (string) (ord($c) - 55) : $c) as $digit) {
                $rest = ($rest * 10 + (int) $digit) % 97;
            }
        }

        return $rest === 1;
    }
}
