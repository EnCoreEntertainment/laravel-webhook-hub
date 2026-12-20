<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AuditLogResource;
use App\Models\AuditLog;
use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AuditController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $tenant = $this->tenant($request);
        $query = AuditLog::query()->where('tenant_id', $tenant->id);

        if ($request->filled('action')) {
            $query->where('action', (string) $request->query('action'));
        }

        if ($request->filled('subject_type')) {
            $query->where('subject_type', (string) $request->query('subject_type'));
        }

        $perPage = (int) $request->query('per_page', 15);
        $perPage = $perPage < 1 ? 15 : min($perPage, 100);

        $paginator = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        return AuditLogResource::collection($paginator);
    }

    private function tenant(Request $request): Tenant
    {
        $user = $request->user();

        if (! $user instanceof Tenant) {
            abort(401, 'Unauthenticated.');
        }

        return $user;
    }
}
