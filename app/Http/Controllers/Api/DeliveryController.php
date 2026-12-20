<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\RedriveDelivery;
use App\Http\Controllers\Controller;
use App\Http\Resources\OutboundDeliveryResource;
use App\Models\OutboundDelivery;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class DeliveryController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $tenant = $this->tenant($request);
        $query = OutboundDelivery::query()->where('tenant_id', $tenant->id);

        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }

        if ($request->filled('endpoint_id')) {
            $query->where('endpoint_id', (int) $request->query('endpoint_id'));
        }

        $paginator = $query
            ->orderByDesc('id')
            ->paginate($this->perPage($request))
            ->withQueryString();

        return OutboundDeliveryResource::collection($paginator);
    }

    public function show(Request $request, int $id): OutboundDeliveryResource
    {
        $tenant = $this->tenant($request);

        $delivery = OutboundDelivery::query()
            ->with('attemptHistory')
            ->where('tenant_id', $tenant->id)
            ->findOrFail($id);

        return new OutboundDeliveryResource($delivery);
    }

    public function redrive(Request $request, int $id, RedriveDelivery $redrive): JsonResponse
    {
        $tenant = $this->tenant($request);

        $delivery = OutboundDelivery::query()
            ->where('tenant_id', $tenant->id)
            ->findOrFail($id);

        $redrive->handle($delivery, 'tenant', $tenant->id);

        return response()->json([
            'status' => 'queued',
            'delivery_id' => (string) $delivery->id,
        ], 202);
    }

    private function tenant(Request $request): Tenant
    {
        $user = $request->user();

        if (! $user instanceof Tenant) {
            abort(401, 'Unauthenticated.');
        }

        return $user;
    }

    private function perPage(Request $request): int
    {
        $perPage = (int) $request->query('per_page', 15);

        if ($perPage < 1) {
            return 15;
        }

        return min($perPage, 100);
    }
}
