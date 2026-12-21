<?php

namespace App\Models;

use Spatie\Permission\Models\Role as SpatieRole;
use Illuminate\Support\Facades\Auth;
use App\Models\AdminActivityLog;

class AdminRole extends SpatieRole
{
    // Optional: Set default guard
    protected $guard_name = 'admin';

    protected $fillable = [
        'name',
        'guard_name',
    ];

    /**
     * Override create to log activity automatically
     */
    public static function create(array $attributes = [])
    {
        $role = parent::create($attributes);

        // Log creation
        AdminActivityLog::track(
            'Role',
            "Created new role: {$role->name}",
            ['admin_user_id' => Auth::guard('admin')->id() ?? null]
        );

        return $role;
    }
}
