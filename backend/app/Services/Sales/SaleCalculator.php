<?php

namespace App\Services\Sales;

use App\Models\Tenant\Company;
use App\Support\Money;

/** Works out discounts and tax. frontend/src/modules/pos/cart.ts must give the same answers. */
class SaleCalculator
{
    /** What is added to a total (or taken off, with a minus) to reach an amount that can be paid in coins. A small bill never becomes free. */
    public static function rounding(int $total, Company $company, int $places): int
    {
        $step = Money::toMinor($company->round_to, $places);
        if ($step <= 0) {
            return 0;
        }
        $rounded = ($company->round_mode === 'down' ? intdiv($total, $step) : Money::mulDiv($total, 1, $step)) * $step;

        return $rounded === 0 ? 0 : $rounded - $total;
    }

    /**
     * @param  list<array{price: string, quantity: string, discount: string, rate: string, includes_tax: bool}>  $lines
     * @return array{lines: list<array{gross: int, discount: int, net: int, tax: int, total: int, full_net: int}>, discount: int, net: int, tax: int, total: int, full_net: int, discountable: int, valid: bool}
     */
    public static function calculate(array $lines, string $billDiscount, int $places): array
    {
        $bill = Money::toMinor($billDiscount, $places);
        $out = [];
        $valid = true;
        $discountable = 0;
        foreach ($lines as $l) {
            $gross = Money::mulDiv(bcmul($l['price'], $l['quantity'], 6), bcpow('10', (string) $places), 1);
            $discount = Money::toMinor($l['discount'], $places);
            $valid = $valid && $discount <= $gross;
            $discountable += $gross - $discount;
            $out[] = ['gross' => $gross, 'discount' => $discount];
        }
        $valid = $valid && $bill <= $discountable;
        $totals = ['discount' => 0, 'net' => 0, 'tax' => 0, 'total' => 0, 'full_net' => 0];
        if (! $valid) {
            return ['lines' => [], ...$totals, 'discountable' => $discountable, 'valid' => false];
        }

        $before = 0;
        foreach ($out as $i => &$line) {
            $l = $lines[$i];
            $after = $before + $line['gross'] - $line['discount'];
            // The bill discount is spread over the lines, because each line can have a different tax rate.
            $line['discount'] += $discountable > 0 ? Money::share($bill, $before, $after, $discountable) : 0;
            $before = $after;
            [$line['net'], $line['tax']] = self::tax($line['gross'] - $line['discount'], $l['rate'], $l['includes_tax']);
            $line['total'] = $line['net'] + $line['tax'];
            $line['full_net'] = self::tax($line['gross'], $l['rate'], $l['includes_tax'])[0];
            foreach ($totals as $key => $_) {
                $totals[$key] += $line[$key];
            }
        }

        return ['lines' => $out, ...$totals, 'discountable' => $discountable, 'valid' => true];
    }

    /** @return array{int, int} net and tax */
    private static function tax(int $amount, string $rate, bool $included): array
    {
        $r = (int) bcmul($rate, '1000', 0);
        if ($included) {
            $net = Money::mulDiv($amount, 100000, 100000 + $r);

            return [$net, $amount - $net];
        }

        return [$amount, Money::mulDiv($amount, $r, 100000)];
    }
}
