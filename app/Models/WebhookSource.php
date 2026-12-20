<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Database\Factories\WebhookSourceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $slug
 * @property string $secret_encrypted
 * @property string $signature_header
 * @property string $timestamp_header
 * @property int $tolerance_seconds
 * @property bool $active
 */
class WebhookSource extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<WebhookSourceFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'slug',
        'secret_encrypted',
        'signature_header',
        'timestamp_header',
        'tolerance_seconds',
        'active',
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
            'tolerance_seconds' => 'integer',
            'active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<WebhookEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(WebhookEvent::class, 'source_id');
    }
}
