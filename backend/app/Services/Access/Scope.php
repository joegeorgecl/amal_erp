<?php

namespace App\Services\Access;

use App\Models\Tenant\Branch;
use App\Models\Tenant\Company;

/** Where a permission applies: whole tenant (both null), one company, or one branch of a company. */
final readonly class Scope
{
    public function __construct(public ?int $companyId = null, public ?int $branchId = null) {}

    public static function tenant(): self
    {
        return new self;
    }

    public static function company(Company|int $company): self
    {
        return new self($company instanceof Company ? $company->id : $company);
    }

    public static function branch(Branch $branch): self
    {
        return new self($branch->company_id, $branch->id);
    }

    /** True when something granted at this scope also applies at $other. */
    public function covers(self $other): bool
    {
        if ($this->companyId === null) {
            return true;
        }
        if ($this->companyId !== $other->companyId) {
            return false;
        }

        return $this->branchId === null || $this->branchId === $other->branchId;
    }
}
