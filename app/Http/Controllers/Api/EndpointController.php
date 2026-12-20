<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\SsrfBlockedException;
use App\Http\Controllers\Controller;
use App\Http\Resources\OutboundEndpointResource;
use App\Models\OutboundEndpoint;
use App\Models\Tenant;
use App\Services\AuditLogger;
use App\Services\SsrfGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class EndpointController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $tenant = $this->tenant($request);
        $query = OutboundEndpoint::query()->where('tenant_id', $tenant->id);

        $paginator = $query
            ->orderByDesc('id')
            ->paginate($this->perPage($request))
            ->withQueryString();

        return OutboundEndpointResource::collection($paginator);
    }

    public function store(Request $request, SsrfGuard $ssrf, AuditLogger $audit): JsonResponse
    {
        $tenant = $this->tenant($request);

        $validator = Validator::make($request->all(), [
            'url' => ['required', 'string', 'max:2048'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string', 'max:255'],
            'active' => ['sometimes', 'boolean'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $url = trim((string) $request->input('url'));

        try {
            $ssrf->assertAllowed($url);
        } catch (SsrfBlockedException $exception) {
            throw ValidationException::withMessages([
                'url' => [$exception->getMessage()],
            ]);
        }

        /** @var list<string> $events */
        $events = array_values(array_unique(array_map(
            static fn (mixed $event): string => (string) $event,
            (array) $request->input('events', []),
        )));

        $secret = OutboundEndpoint::generateSecret();
        $active = $request->has('active') ? $request->boolean('active') : true;

        $endpoint = OutboundEndpoint::create([
            'tenant_id' => $tenant->id,
            'url' => $url,
            'secret_encrypted' => $secret,
            'events' => $events,
            'active' => $active,
        ]);

        $audit->log(
            'endpoint.created',
            OutboundEndpoint::class,
            $endpoint->id,
            $tenant->id,
            'tenant',
            $tenant->id,
            ['url' => $url, 'events' => $events, 'active' => $active],
        );

        /** @var array<string, mixed> $data */
        $data = (new OutboundEndpointResource($endpoint))->resolve($request);
        $data['secret'] = $secret;

        return response()->json(['data' => $data], 201);
    }

    public function destroy(Request $request, int $id, AuditLogger $audit): Response
    {
        $tenant = $this->tenant($request);

        $endpoint = OutboundEndpoint::query()
            ->where('tenant_id', $tenant->id)
            ->findOrFail($id);

        $audit->log(
            'endpoint.deleted',
            OutboundEndpoint::class,
            $endpoint->id,
            $tenant->id,
            'tenant',
            $tenant->id,
            ['url' => $endpoint->url, 'events' => $endpoint->events],
        );

        $endpoint->delete();

        return response()->noContent();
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
