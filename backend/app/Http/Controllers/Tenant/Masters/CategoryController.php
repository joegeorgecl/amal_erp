<?php

namespace App\Http\Controllers\Tenant\Masters;

use App\Http\Controllers\Tenant\MasterController;
use App\Models\Tenant\Category;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class CategoryController extends MasterController
{
    protected string $model = Category::class;

    protected string $viewPermission = 'products.view';

    protected string $managePermission = 'products.manage';

    protected function rules(Request $request, int $companyId, ?Model $record): array
    {
        return [
            ...$this->names(),
            'parent_id' => ['nullable', 'integer', $this->ref('categories', $companyId)],
            'tax_group_id' => ['nullable', 'integer', $this->ref('tax_groups', $companyId)],
        ];
    }

    protected function check(array $data, int $companyId, ?Model $record): void
    {
        $this->assertNoLoop($data['parent_id'] ?? null, $record);
    }
}
