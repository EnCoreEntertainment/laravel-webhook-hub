<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\OutboundEndpoint;
use App\Models\Tenant;
use App\Models\User;

class OutboundEndpointPolicy
{
    public function viewAny(User|Tenant $actor): bool
    {
        return $actor instanceof User && $actor->is_admin;
    }

    public function view(User|Tenant $actor, OutboundEndpoint $endpoint): bool
    {
        if ($actor instanceof User) {
            return $actor->is_admin;
        }

        return $actor->id === $endpoint->tenant_id;
    }

    public function create(User|Tenant $actor): bool
    {
        return $actor instanceof User && $actor->is_admin;
    }

    public function update(User|Tenant $actor, OutboundEndpoint $endpoint): bool
    {
        return $actor instanceof User && $actor->is_admin;
    }

    public function delete(User|Tenant $actor, OutboundEndpoint $endpoint): bool
    {
        return $actor instanceof User && $actor->is_admin;
    }

    public function deleteAny(User|Tenant $actor): bool
    {
        return $actor instanceof User && $actor->is_admin;
    }
}
