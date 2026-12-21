<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FlightTransaction extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'user_id',
        'reference',
        'idempotency_key',
        'amount',
        'status',
        'flight_details',
        'response_data',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'flight_details' => 'array',
        'response_data' => 'array',
    ];

    /**
     * Get the user that owns the FlightTransaction
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
