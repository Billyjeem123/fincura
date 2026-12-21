<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UsdtTransaction extends Model
{
    use HasFactory;

    protected $fillable = [
        'usdt_wallet_id',
        'to_address',
        'hash',
        'reference',
        'type',
        'action',
        'chain',
        'amount',
        'amount_after',
        'amount_before',
        'fees',
        'channel',
        'description',
        'confirmations',
        'idempotency_key',
        'status',
        'response_data',
        'failure_reason',
    ];

    protected $casts = [
        'response_data' => 'array',
    ];

    public function usdtWallet(): BelongsTo
    {
        return $this->belongsTo(UsdtWallet::class);
    }

    /**
     * Log a new transaction safely with idempotency checks.
     *
     * @param UsdtWallet $wallet
     * @param array $payload
     * @return static|null
     */
    public static function log(UsdtWallet $wallet, array $payload): ?self
    {
        $hash      = $payload['hash'] ?? null;
        $reference = $payload['reference'] ?? null;
        $idempotencyKey = $payload['idempotency_key'] ?? null;

        $existing = self::query()
            ->when($hash, fn($q) => $q->where('hash', $hash))
            ->when($reference, fn($q) => $q->orWhere('reference', $reference))
            ->when($idempotencyKey, fn($q) => $q->orWhere('idempotency_key', $idempotencyKey))
            ->lockForUpdate()
            ->first();

        if ($existing) {
            return $existing;
        }

        return self::create([
            'usdt_wallet_id' => $wallet->id,
            'to_address'     => $payload['to_address'] ?? null,
            'hash'           => $hash,
            'reference'      => $reference,
            'type'           => $payload['type'] ?? null,
            'action'         => $payload['action'] ?? null,
            'chain'          => $payload['chain'] ?? null,
            'amount'         => $payload['amount'] ?? 0,
            'amount_before'  => $payload['amount_before'] ?? null,
            'amount_after'   => $payload['amount_after'] ?? null,
            'fees'           => $payload['fees'] ?? 0,
            'channel'        => $payload['channel'] ?? null,
            'description'    => $payload['description'] ?? null,
            'confirmations'  => $payload['confirmations'] ?? null,
            'idempotency_key' => $idempotencyKey,
            'status'         => $payload['status'] ?? 'completed',
            'response_data'  => $payload['response_data'] ?? null,
            'failure_reason' => $payload['failure_reason'] ?? null,
        ]);
    }
}
