<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CryptoProvider extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'image', 'wallet_address', 'rate', 'symbol', 'qr_code', 'network', 'minimum_amount'];


    /**
     * Get all transactions for this provider.
     */
    public function transactions()
    {
        return $this->hasMany(CryptoTransaction::class, 'provider_id');
    }
}
