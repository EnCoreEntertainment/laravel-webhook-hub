<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\RedriveEvent;
use App\Http\Controllers\Controller;
use App\Http\Resources\WebhookEventResource;
use App\Models\Tenant;
use App\Models\WebhookEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Throwable;

class EventController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $tenant = $this->tenant($request);
        $query = WebhookEvent::query()->where('tenant_id', $tenant->id);

        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }

        if ($request->filled('type')) {
            $query->where('event_type', (string) $request->query('type'));
        }

        if ($request->filled('from')) {
            try {
                $query->where('received_at', '>=', Carbon::parse((string) $request->query('from')));
            } catch (Throwable) {
                // Ignore unparseable date filters; the list remains usable.
            }
        }

        if ($request->filled('to')) {
            try {
                $query->where('received_at', '<=', Carbon::parse((string) $request->query('to')));
            } catch (Throwable) {
                // Ignore unparseable date filters; the list remains usable.
            }
        }

        $paginator = $query
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($request))
            ->withQueryString();

        return WebhookEventResource::collection($paginator);
    }

    public function show(Request $request, int $id): WebhookEventResource
    {
        $tenant = $this->tenant($request);

        $event = WebhookEvent::query()
            ->where('tenant_id', $tenant->id)
            ->findOrFail($id);

        return new WebhookEventResource($event);
    }

    public function redrive(Request $request, int $id, RedriveEvent $redrive): JsonResponse
    {
        $tenant = $this->tenant($request);

        $event = WebhookEvent::query()
            ->where('tenant_id', $tenant->id)
            ->findOrFail($id);

        $redrive->handle($event, 'tenant', $tenant->id);

        return response()->json([
            'status' => 'queued',
            'event_id' => (string) $event->id,
        ], 202);
    }

    public function export(Request $request, int $id): JsonResponse
    {
        $tenant = $this->tenant($request);

        $event = WebhookEvent::query()
            ->where('tenant_id', $tenant->id)
            ->findOrFail($id);

        $data = (new WebhookEventResource($event))->resolve($request);

        return response()->json(
            ['data' => $data],
            200,
            ['Content-Disposition' => 'attachment; filename="event-'.$event->id.'.json"'],
        );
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
