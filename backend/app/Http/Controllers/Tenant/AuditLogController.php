<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\AuditLog;
use App\Services\Access\AccessControl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    public function index(Request $request, AccessControl $access): JsonResponse
    {
        $access->authorizeAnywhere($request->user(), 'audit.view');
        $query = $access->restrict(AuditLog::with('user:id,name'), $request->user(), 'audit.view', 'company_id', 'branch_id');

        return response()->json($query->latest('id')->paginate(50));
    }
}
