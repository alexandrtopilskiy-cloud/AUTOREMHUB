<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class StoIntegration extends Model
{
    protected $guarded = ['*'];

    protected $hidden = ['incoming_token_hash', 'outgoing_token'];

    protected function casts(): array
    {
        return [
            'outgoing_token' => 'encrypted',
            'active' => 'boolean',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
