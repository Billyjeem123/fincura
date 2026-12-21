<?php

namespace App\Models;

#  use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Helpers\Utility;
use App\Services\ActivityTracker;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use Symfony\Component\HttpKernel\HttpCache\Esi;

class RestrictedUsers extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, HasRoles, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'first_name',
        'last_name',
        'maiden',
        'email',
        'password',
        'phone',
        'pin',
        'referral_code',
        'referral_bonus',
        'account_level',
        'remember_token',
        'username',
        'otp',
        'role',
        'kyc_status',
        'kyc_type',
        'device_token',
        'device_type',
        'is_account_restricted',
        'is_ban',
        'view',
        'reason_restriction',
        'restriction_date',
        'image',
        'is_active',
        'has_received_migration_transfer'
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'has_exceeded_limit' => 'boolean',
        'has_received_migration_transfer' => 'boolean',
    ];

    public function restricted_wallet()
    {
        return $this->hasOne(RestrictedUsersBalance::class, 'restricted_user_id');
    }

}




