<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\OutboundDelivery;
use App\Models\Tenant;
use App\Models\User;

class OutboundDeliveryPolicy
{
    public function viewAny(User|Tenant $actor): bool
    {
        return $actor instanceof User && $actor->is_admin;
    }

    public function view(User|Tenant $actor, OutboundDelivery $delivery): bool
    {
        if ($actor instanceof User) {
            return $actor->is_admin;
        }

        return $actor->id === $delivery->tenant_id;
    }

    public function redrive(User|Tenant $actor, OutboundDelivery $delivery): bool
    {
        return $this->view($actor, $delivery);
    }

    public function create(User|Tenant $actor): bool
    {
        return false;
    }

    public function update(User|Tenant $actor, OutboundDelivery $delivery): bool
    {
        return false;
    }

    public function delete(User|Tenant $actor, OutboundDelivery $delivery): bool
    {
        return false;
    }
}
