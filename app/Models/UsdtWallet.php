<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class UsdtWallet extends Model
{
    protected $fillable = [
        'user_id',
        'address',
        'balance',
        'network',
        'mode',
        'status',
        'last_synced_at',
    ];

    protected $casts = [
        'balance' => 'decimal:8',
    ];

    /**
     * Get the user that owns the wallet
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get all transactions for this wallet
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(UsdtTransaction::class);
    }

    public static function credit($userId, $amount): array
    {
        $wallet = self::firstOrCreate(['user_id' => $userId]);

        $before = $wallet->balance;
        $wallet->balance = bcadd($wallet->balance, $amount, 8);
        $wallet->save();

        return [
            'before' => $before,
            'after' => $wallet->balance,
            'wallet' => $wallet
        ];
    }

    public static function debit($userId, $amount, $throwOnFailure = true): array
    {
        $wallet = self::where('user_id', $userId)->lockForUpdate()->first();

        if (!$wallet || bccomp($wallet->balance, $amount, 8) < 0) {
            if ($throwOnFailure) {
                throw new \Exception('Insufficient USDT balance.');
            }
            return ['success' => false, 'message' => 'Insufficient balance'];
        }

        $before = $wallet->balance;
        $wallet->balance = bcsub($wallet->balance, $amount, 8);
        $wallet->save();

        return [
            'success' => true,
            'before' => $before,
            'after' => $wallet->balance,
            'wallet' => $wallet
        ];
    }


}
