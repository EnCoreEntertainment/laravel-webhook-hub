<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\DeliveryAttemptFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $delivery_id
 * @property int $attempt
 * @property int|null $status_code
 * @property int|null $response_ms
 * @property string|null $error
 * @property Carbon $started_at
 * @property Carbon|null $finished_at
 */
class DeliveryAttempt extends Model
{
    /** @use HasFactory<DeliveryAttemptFactory> */
    use HasFactory;

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'delivery_id',
        'attempt',
        'status_code',
        'response_ms',
        'error',
        'started_at',
        'finished_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempt' => 'integer',
            'status_code' => 'integer',
            'response_ms' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<OutboundDelivery, $this>
     */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(OutboundDelivery::class, 'delivery_id');
    }
}
