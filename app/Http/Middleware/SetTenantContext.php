<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

class SetTenantContext
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof Tenant) {
            abort(401, 'Unauthenticated.');
        }

        $previous = $this->tenantContext->id();
        $this->tenantContext->set($user->id);
        Context::add(['tenant_id' => $user->id]);

        try {
            return $next($request);
        } finally {
            $this->tenantContext->set($previous);
            Context::forget('tenant_id');
        }
    }
}
