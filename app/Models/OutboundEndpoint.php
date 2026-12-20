<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Database\Factories\OutboundEndpointFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $url
 * @property string $secret_encrypted
 * @property list<string> $events
 * @property bool $active
 * @property int $consecutive_failures
 * @property Carbon|null $circuit_open_until
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class OutboundEndpoint extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<OutboundEndpointFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'url',
        'secret_encrypted',
        'events',
        'active',
        'consecutive_failures',
        'circuit_open_until',
    ];

    /** @var list<string> */
    protected $hidden = ['secret_encrypted'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'secret_encrypted' => 'encrypted',
            'events' => 'array',
            'active' => 'boolean',
            'consecutive_failures' => 'integer',
            'circuit_open_until' => 'datetime',
        ];
    }

    /**
     * @return HasMany<OutboundDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(OutboundDelivery::class, 'endpoint_id');
    }

    public function subscribesTo(string $eventType): bool
    {
        return in_array($eventType, $this->events ?? [], true);
    }

    public static function generateSecret(): string
    {
        return 'whsec_'.bin2hex(random_bytes(24));
    }
}
