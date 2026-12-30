<?php

namespace App\Services\Sales;

use App\Models\Tenant\User;
use Carbon\CarbonInterface;

/** How a sale made without internet differs from one made at the server. */
class OfflineSale
{
    /** @var list<string> what a manager should look at */
    public array $remarks = [];

    /** @param  User  $approver  whose rights count: the cashier's, or those of the manager who records it later */
    public function __construct(public readonly string $number, public readonly CarbonInterface $soldAt, public readonly User $approver) {}
}
