<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SafeHavenIdentityVerification extends Model
{
    use HasFactory;

    protected $table = 'safehaven_identity_verifications';

    protected $fillable = [
        'user_id',
        'identity_id',
        'identity_type',
        'identity_number_hash',
        'external_reference',
        'email_address',
        'phone_number',
        'status',
        'otp_verified',
        'account_provisioned_at',
        'account_email_sent_at',
        'last_error',
    ];

    protected $casts = [
        'otp_verified'           => 'boolean',
        'account_provisioned_at' => 'datetime',
        'account_email_sent_at'  => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
