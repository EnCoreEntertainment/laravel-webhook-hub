<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Database\Factories\OutboundDeliveryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $endpoint_id
 * @property int|null $webhook_event_id
 * @property string $event_type
 * @property string $webhook_id
 * @property array<string, mixed> $payload
 * @property string $status
 * @property int $attempts
 * @property Carbon|null $next_attempt_at
 * @property int|null $last_response_code
 * @property string|null $last_error
 * @property Carbon|null $delivered_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class OutboundDelivery extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<OutboundDeliveryFactory> */
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_DELIVERING = 'delivering';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_FAILED = 'failed';

    public const STATUS_DEAD = 'dead';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_DELIVERING,
        self::STATUS_DELIVERED,
        self::STATUS_FAILED,
        self::STATUS_DEAD,
    ];

    /** @var list<string> */
    public const DLQ_STATUSES = [
        self::STATUS_FAILED,
        self::STATUS_DEAD,
    ];

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'endpoint_id',
        'webhook_event_id',
        'event_type',
        'webhook_id',
        'payload',
        'status',
        'attempts',
        'next_attempt_at',
        'last_response_code',
        'last_error',
        'delivered_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'last_response_code' => 'integer',
            'delivered_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<OutboundEndpoint, $this>
     */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(OutboundEndpoint::class, 'endpoint_id');
    }

    /**
     * @return BelongsTo<WebhookEvent, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(WebhookEvent::class, 'webhook_event_id');
    }

    /**
     * @return HasMany<DeliveryAttempt, $this>
     */
    public function attemptHistory(): HasMany
    {
        return $this->hasMany(DeliveryAttempt::class, 'delivery_id')->orderBy('attempt');
    }
}
