<?php

namespace App\Http\Controllers\Central;

use App\Http\Controllers\Controller;
use App\Models\Central\ActivityLog;
use App\Models\Central\Plan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlanController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => Plan::orderBy('id')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $plan = Plan::create($this->validated($request));
        ActivityLog::record('plan.created', details: ['plan' => $plan->name]);

        return response()->json($plan, 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $plan = Plan::findOrFail($id);
        $plan->update($this->validated($request, $plan));
        ActivityLog::record('plan.updated', details: ['plan' => $plan->name]);

        return response()->json($plan);
    }

    private function validated(Request $request, ?Plan $plan = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('plans')->ignore($plan)],
            'monthly_price' => 'required|numeric|min:0|max:9999999',
            'annual_price' => 'required|numeric|min:0|max:9999999',
            'currency' => 'required|string|size:3|uppercase',
            'trial_days' => 'required|integer|min:0|max:365',
            'max_companies' => 'nullable|integer|min:1',
            'max_branches' => 'nullable|integer|min:1',
            'max_users' => 'nullable|integer|min:1',
            'is_active' => 'boolean',
        ]);
    }
}
