<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FlightBooking extends Model
{
    use HasFactory;

    // Booking lifecycle statuses (backward-compatible + explicit fulfillment states)
    public const STATUS_PENDING = 'pending';
    public const STATUS_PAID_TICKETING_PENDING = 'paid_ticketing_pending';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_NEEDS_RECONCILIATION = 'needs_reconciliation';
    public const STATUS_FAILED = 'failed';
    public const STATUS_FAILED_EXCEPTION = 'failed_exception';
    public const STATUS_REFUND_PROCESSING = 'refund_processing';
    public const STATUS_REFUNDED = 'refunded';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PAID_TICKETING_PENDING,
        self::STATUS_CONFIRMED,
        self::STATUS_NEEDS_RECONCILIATION,
        self::STATUS_FAILED,
        self::STATUS_FAILED_EXCEPTION,
        self::STATUS_REFUND_PROCESSING,
        self::STATUS_REFUNDED,
    ];

    // Independent provider payment lifecycle
    public const PAYMENT_UNPAID = 'unpaid';
    public const PAYMENT_PROCESSING = 'payment_processing';
    public const PAYMENT_PAID = 'paid';
    public const PAYMENT_FAILED = 'failed';
    public const PAYMENT_UNKNOWN_TIMEOUT = 'unknown_timeout';
    public const PAYMENT_REFUND_PROCESSING = 'refund_processing';
    public const PAYMENT_REFUNDED = 'refunded';

    // Independent ticket issuance lifecycle
    public const TICKETING_NOT_STARTED = 'not_started';
    public const TICKETING_MANUAL_REQUIRED = 'manual_ticketing_required';
    public const TICKETING_ISSUED = 'issued';
    public const TICKETING_FAILED = 'failed';
    public const TICKETING_CANCELLED = 'cancelled';

    protected $fillable = [
        'user_id',
        'provider_booking_id',
        'pnr_number',
        'status',
        'provider_payment_status',
        'ticketing_status',
        'ticket_numbers',
        'transaction_log_id',
        'refund_transaction_log_id',
        'payment_idempotency_key',
        'payment_request_fingerprint',
        'payment_claimed_at',
        'provider_paid_at',
        'ticketed_at',
        'invoice_sent_at',
        'manual_ticketing_notified_at',
        'provider_verification_notes',
        'airline_name',
        'departure_code',
        'arrival_code',
        'departure_name',
        'arrival_name',
        'departure_date',
        'return_date',
        'passenger_count',
        'lead_passenger_name',
        'lead_passenger_email',
        'amount',
        'charges',
        'total_amount',
        'currency',
        'passengers',
        'flight_details',
        'booking_data',
        'ticket_data',
    ];

    protected $casts = [
        'departure_date' => 'datetime',
        'return_date' => 'datetime',
        'payment_claimed_at' => 'datetime',
        'provider_paid_at' => 'datetime',
        'ticketed_at' => 'datetime',
        'invoice_sent_at' => 'datetime',
        'manual_ticketing_notified_at' => 'datetime',
        'ticket_numbers' => 'array',
        'passengers' => 'array',
        'flight_details' => 'array',
        'booking_data' => 'array',
        'ticket_data' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transactionLog(): BelongsTo
    {
        return $this->belongsTo(TransactionLog::class, 'transaction_log_id');
    }

    public function refundTransactionLog(): BelongsTo
    {
        return $this->belongsTo(TransactionLog::class, 'refund_transaction_log_id');
    }

    public function scopeForUser($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }

    public function scopeWithStatus($query, ?string $status)
    {
        if ($status) {
            $query->where('status', $status);
        }

        return $query;
    }

    public function scopeUpcoming($query)
    {
        return $query->whereNotNull('departure_date')
            ->where('departure_date', '>=', now()->startOfDay());
    }

    public function scopePast($query)
    {
        return $query->whereNotNull('departure_date')
            ->where('departure_date', '<', now()->startOfDay());
    }

    public function getIsUpcomingAttribute(): ?bool
    {
        if (!$this->departure_date) {
            return null;
        }

        return $this->departure_date->gte(now()->startOfDay());
    }
}
