<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReferralReward extends Model
{
    protected $fillable = [
        'referrer_id',
        'referee_id',
        'referral_id',
        'transaction_id',
        'reward_transaction_id',
        'reward_amount',
        'referee_deposit_amount',
        'status',
        'rewarded_at'
    ];

    protected $casts = [
        'reward_amount' => 'decimal:2',
        'referee_deposit_amount' => 'decimal:2',
        'rewarded_at' => 'datetime'
    ];

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referrer_id');
    }

    public function referee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referee_id');
    }

    public function referral(): BelongsTo
    {
        return $this->belongsTo(Referral::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(TransactionLog::class, 'transaction_id');
    }

    public function rewardTransaction(): BelongsTo
    {
        return $this->belongsTo(TransactionLog::class, 'reward_transaction_id');
    }
}
