<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Tenant;
use App\Models\User;
use App\Models\WebhookEvent;

class WebhookEventPolicy
{
    public function viewAny(User|Tenant $actor): bool
    {
        return $actor instanceof User && $actor->is_admin;
    }

    public function view(User|Tenant $actor, WebhookEvent $event): bool
    {
        if ($actor instanceof User) {
            return $actor->is_admin;
        }

        return $actor->id === $event->tenant_id;
    }

    public function redrive(User|Tenant $actor, WebhookEvent $event): bool
    {
        return $this->view($actor, $event);
    }

    public function create(User|Tenant $actor): bool
    {
        return false;
    }

    public function update(User|Tenant $actor, WebhookEvent $event): bool
    {
        return false;
    }

    public function delete(User|Tenant $actor, WebhookEvent $event): bool
    {
        return false;
    }
}
