<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinancialDiscrepancy extends Model
{
    protected $fillable = [
        'user_id',
        'transaction_log_id',
        'provider',
        'discrepancy_type',
        'virtual_account_number',
        'sweep_reference',
        'local_wallet_balance',
        'required_amount',
        'provider_reported_balance',
        'status',
        'provider_error_message',
        'context',
        'resolved_at',
        'resolved_by',
        'resolution_notes',
    ];

    protected $casts = [
        'context'     => 'array',
        'resolved_at' => 'datetime',
    ];


    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(TransactionLog::class, 'transaction_log_id');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
