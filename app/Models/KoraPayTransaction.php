<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KoraPayTransaction extends Model
{
    use HasFactory;

    protected $table = 'korapay_transactions';

    protected $fillable = [
        'user_id',
        'reference',
        'provider_reference',
        'type',
        'status',
        'amount',
        'fee',
        'currency',
        'account_number',
        'account_name',
        'bank_code',
        'narration',
        'metadata',
    ];

    protected $casts = [
        'amount'   => 'decimal:2',
        'fee'      => 'decimal:2',
        'metadata' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
