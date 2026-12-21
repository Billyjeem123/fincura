<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class CryptoTransactionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        return [
            'type' => 'Crypto Transactions',
            'id' => $this->id,
            'attributes' => [

            'order_id' => '#TXN-' . $this->created_at->format('Y') . '-' . $this->id,
            'type' => 'crypto_sell',
            'title' => 'Sold ' . ($this->provider->name ?? 'Asset'),
            'symbol' => $this->provider->symbol,
            'network' => $this->provider->network,

            // Financials
            'amount_usd' => (float) $this->amount_usd,
            'crypto_amount_display' => $this->formatCryptoAmount(), // e.g. 0.0042 BTC
            'expected_payout_naira' => (float) $this->expected_naira,
            'rate_applied' => (float) $this->rate_at_time,

            // Status & Branding
            'status' => $this->status, // pending, approved, declined
            'image' => $this->provider->image ? url(Storage::url($this->provider->image)) : null,
            'hash' => $this->transaction_hash,

            'timeline' => [
                [
                    'label' => 'Proof Submitted',
                    'time' => $this->created_at->format('d M Y, h:i A'),
                    'is_completed' => true
                ],
                [
                    'label' => 'Checking Proof',
                    'time' => $this->status !== 'pending' ? $this->updated_at->format('d M Y, h:i A') : null,
                    'is_completed' => in_array($this->status, ['approved', 'declined'])
                ],
                [
                    'label' => $this->status === 'declined' ? 'Failed' : 'Completed',
                    'time' => $this->processed_at ? date('d M Y', strtotime($this->processed_at)) : null,
                    'is_completed' => in_array($this->status, ['approved', 'declined']),
                    'has_error' => $this->status === 'declined'
                ]
            ],
            ],
            'created_at' => $this->created_at->format('M d, h:i A'),
        ];
    }

    /**
     * Helper to display the estimated crypto amount
     */
    private function formatCryptoAmount()
    {
        // You might want to store the actual crypto amount in the DB
        // or estimate it based on the USD value for display
        return $this->crypto_amount . ' ' . $this->provider->symbol;
    }
}
