<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Database\Factories\WebhookEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $source_id
 * @property string $external_id
 * @property string $event_type
 * @property array<string, mixed> $payload
 * @property int $raw_size
 * @property bool $signature_valid
 * @property string $status
 * @property int $attempts
 * @property string|null $last_error
 * @property string|null $request_id
 * @property Carbon $received_at
 * @property Carbon|null $processed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class WebhookEvent extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<WebhookEventFactory> */
    use HasFactory;

    public const STATUS_RECEIVED = 'received';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_PROCESSED = 'processed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_IGNORED = 'ignored';

    public const STATUS_DUPLICATE = 'duplicate';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_RECEIVED,
        self::STATUS_QUEUED,
        self::STATUS_PROCESSING,
        self::STATUS_PROCESSED,
        self::STATUS_FAILED,
        self::STATUS_IGNORED,
        self::STATUS_DUPLICATE,
    ];

    /** @var list<string> */
    public const TERMINAL_STATUSES = [
        self::STATUS_PROCESSED,
        self::STATUS_IGNORED,
        self::STATUS_FAILED,
        self::STATUS_DUPLICATE,
    ];

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'source_id',
        'external_id',
        'event_type',
        'payload',
        'raw_size',
        'signature_valid',
        'status',
        'attempts',
        'last_error',
        'request_id',
        'received_at',
        'processed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'raw_size' => 'integer',
            'signature_valid' => 'boolean',
            'attempts' => 'integer',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<WebhookSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(WebhookSource::class, 'source_id');
    }

    /**
     * @return HasMany<OutboundDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(OutboundDelivery::class, 'webhook_event_id');
    }

    public function isFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }

    public function isProcessed(): bool
    {
        return $this->status === self::STATUS_PROCESSED;
    }
}
