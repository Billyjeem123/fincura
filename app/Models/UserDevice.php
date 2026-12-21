<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class UserDevice extends Model
{
    use HasFactory;


    protected $fillable = [
        'user_id', 'device_id', 'device_fingerprint', 'device_name',
        'device_type', 'platform', 'app_version',
        'is_active', 'last_active_at', 'is_new_device', 'verified_at', 'restriction_lifted_at',
    ];

    protected $casts = [
'is_active' => 'boolean',
'last_active_at' => 'datetime',
'verified_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Check if another user is already using this device
     */
    public static function isDeviceInUse($deviceId, $excludeUserId = null)
    {
        $query = self::where('device_id', $deviceId)->where('is_active', true);

        if ($excludeUserId) {
            $query->where('user_id', '!=', $excludeUserId);
        }

        return $query->exists();
    }

    /**
     * Get the user currently using this device
     */
    public static function getCurrentDeviceUser($deviceId)
    {
        $device = self::where('device_id', $deviceId)->where('is_active', true)->first();
        return $device ? $device->user : null;
    }


    /**
     * Check if device is still under new device restriction (24 hours)
     */
    public function isUnderRestriction(): bool
    {
        if (!$this->is_new_device || !$this->verified_at) {
            return false;
        }

        return $this->verified_at->addHours(24)->isFuture();
    }

    /**
     * Get hours remaining for restriction
     */
    public function getRemainingRestrictionHours(): float
    {
        if (!$this->isUnderRestriction()) {
            return 0;
        }

        return now()->diffInHours($this->verified_at->addHours(24), false);
    }


    /**
     * Lift the new device restriction
     */
    public function liftRestriction(): void
    {
        $this->update([
            'is_new_device' => false,
            'restriction_lifted_at' => now()
        ]);
    }

}
