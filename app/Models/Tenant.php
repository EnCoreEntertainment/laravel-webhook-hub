<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property string $name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Tenant extends Authenticatable
{
    /** @use HasFactory<TenantFactory> */
    use HasApiTokens, HasFactory;

    /** @var list<string> */
    protected $fillable = ['name'];

    /**
     * @return HasMany<WebhookSource, $this>
     */
    public function sources(): HasMany
    {
        return $this->hasMany(WebhookSource::class);
    }

    /**
     * @return HasMany<WebhookEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(WebhookEvent::class);
    }

    /**
     * @return HasMany<OutboundEndpoint, $this>
     */
    public function endpoints(): HasMany
    {
        return $this->hasMany(OutboundEndpoint::class);
    }

    /**
     * @return HasMany<OutboundDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(OutboundDelivery::class);
    }

    /**
     * @return HasMany<AuditLog, $this>
     */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }
}
