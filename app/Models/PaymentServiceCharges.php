<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PaymentServiceCharges extends Model
{
    use HasFactory;

    protected $fillable = ['services', 'amount'];



    public static function get($service, $default = null)
    {
        return static::where('services', $service)->value('amount') ?? $default;
    }


}
