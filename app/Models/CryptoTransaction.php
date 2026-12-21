<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CryptoTransaction extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    /**
     * Get the provider that owns the transaction.
     */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(CryptoProvider::class, 'provider_id');
    }

    /**
     * Get the user who made the transaction.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
