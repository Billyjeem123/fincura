<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class RestrictedTransactionLog extends Model
{
    use HasFactory;

    protected $table = 'restricted_transaction_logs';

    protected $fillable = [
        'transaction_reference',
        'vtpass_transaction_id',
        'restricted_user_id',
        'wallet_id',
        'type',
        'amount',
        'charges',
        'amount_before',
        'amount_after',
        'payload',
        'description',
        'image',
        'status',
        'provider',
        'channel',
        'category',
        'idempotency_key',
        'service_type',
        'fee_sweep_status',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'charges' => 'decimal:2',
        'amount_before' => 'decimal:2',
        'amount_after' => 'decimal:2',
        'payload' => 'array',
    ];

    public function restrictedUser()
    {
        return $this->belongsTo(RestrictedUsers::class, 'restricted_user_id');
    }
}
