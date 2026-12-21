<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FlightIdempotencyRecord extends Model
{
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_NEEDS_RECONCILIATION = 'needs_reconciliation';

    protected $fillable = [
        'idempotency_key',
        'user_id',
        'provider_booking_id',
        'request_fingerprint',
        'status',
        'http_status',
        'transaction_log_id',
        'response_payload',
    ];

    protected $casts = [
        'response_payload' => 'array',
    ];
}
