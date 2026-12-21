<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VirtualAccount extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'account_number',
        'bank_name',
        'account_name',
        'provider',
        'raw_response',
        'wallet_id',
        'account_ref',
        'account_holder_id',
        'bvn',
        'upgrade_message',
        'upgraded_at',
        'upgrade_status',
        'account_ready_email_sent_at',
    ];

    protected $casts = [
        'raw_response'               => 'array',
        'account_ready_email_sent_at' => 'datetime',
    ];


    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'wallet_id');
    }
}
