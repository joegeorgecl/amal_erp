<?php

namespace App\Services\Companies;

use App\Models\Tenant\Branch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Sequence
{
    /** Every numbered document, with the letters it uses unless the shop chooses others. */
    public const KINDS = [
        'INV' => 'Sales invoice', 'SRN' => 'Sales return', 'CN' => 'Credit note', 'QT' => 'Quotation', 'PF' => 'Proforma invoice', 'SO' => 'Sales order', 'DN' => 'Delivery note', 'PR' => 'Purchase request', 'PO' => 'Purchase order',
        'GRN' => 'Goods received', 'PINV' => 'Purchase invoice', 'PRN' => 'Purchase return', 'DBN' => 'Debit note', 'REQ' => 'Stock request', 'TRF' => 'Transfer', 'ADJ' => 'Stock adjustment',
        'RV' => 'Receipt voucher', 'PV' => 'Payment voucher', 'EXP' => 'Expense',
    ];

    /** The next number of a series. Inside a transaction a rollback returns the number, so no gaps appear. */
    public static function next(int $companyId, string $key): int
    {
        return DB::selectOne(
            'INSERT INTO document_sequences (company_id, key, last_value) VALUES (?, ?, 1)
             ON CONFLICT (company_id, key) DO UPDATE SET last_value = document_sequences.last_value + 1 RETURNING last_value',
            [$companyId, $key],
        )->last_value;
    }

    /**
     * The next free code of a customer or vendor, such as C00012. Numbers that somebody already typed in by hand are skipped.
     *
     * @param  class-string<Model>  $model
     */
    public static function code(string $model, int $companyId, string $prefix): string
    {
        do {
            $code = $prefix.str_pad((string) self::next($companyId, (new $model)->getTable()), 5, '0', STR_PAD_LEFT);
        } while ($model::where('company_id', $companyId)->where('code', $code)->exists());

        return $code;
    }

    /** A document number such as MAIN-INV-000001. */
    public static function number(Branch $branch, string $kind): string
    {
        $series = self::series($branch, $kind);

        return self::format($series, self::next($branch->company_id, "$kind:{$series['text']}"));
    }

    /** @return array{prefix: string, digits: int, text: string} `text` is the prefix with today's year filled in */
    public static function series(Branch $branch, string $kind): array
    {
        $row = DB::table('document_series')->where(['branch_id' => $branch->id, 'kind' => $kind])->first();
        $prefix = $row->prefix ?? "$branch->code-$kind-";

        return ['prefix' => $prefix, 'digits' => $row->digits ?? 6, 'text' => self::fill($branch, $prefix)];
    }

    /** {YYYY} and {YY} become the current year, so such a series starts at 1 again every January. */
    public static function fill(Branch $branch, string $prefix): string
    {
        $year = substr($branch->company->today(), 0, 4);

        return str_replace(['{YYYY}', '{YY}'], [$year, substr($year, 2)], $prefix);
    }

    public static function format(array $series, int $value): string
    {
        return $series['text'].str_pad((string) $value, $series['digits'], '0', STR_PAD_LEFT);
    }
}
