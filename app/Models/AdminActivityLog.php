<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class AdminActivityLog extends Model
{
    use HasFactory;


         protected $fillable = [
             'user_id',
             'activity',
             'description',
             'page_url',
             'properties',
             'ip_address',
             'user_agent',
             'created_at'
    ];


    public static function track(string $activity, ?string $description = null, array $properties = []): void
    {
        $adminId = Auth::guard('admin')->check()
            ? Auth::guard('admin')->id()
            : ($properties['admin_user_id'] ?? null);

        AdminActivityLog::create([
            'user_id'     => $adminId,
            'activity'    => $activity,
            'description' => $description,
            'ip_address'  => request()->ip(),
            'user_agent'  => request()->userAgent(),
        ]);
    }

}
