<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminPermission
{
    /**
     * Enforce role/permission checks on admin routes.
     * Super-admins and developers have full access; other admins must hold at least one required permission.
     */
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $admin = Auth::guard('admin')->user();

        if (!$admin || !$admin->is_active) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized admin session.',
                ], 403);
            }

            abort(403, 'Unauthorized admin session.');
        }

        if ($admin->hasRole(['super-admin', 'developer'])) {
            return $next($request);
        }

        $requiredPermissions = [];
        foreach ($permissions as $permissionGroup) {
            foreach (explode('|', $permissionGroup) as $perm) {
                $trimmed = trim($perm);
                if ($trimmed !== '') {
                    $requiredPermissions[] = $trimmed;
                }
            }
        }

        if (empty($requiredPermissions) || !$admin->hasAnyPermission($requiredPermissions)) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'status' => false,
                    'message' => 'You do not have permission to perform this action.',
                ], 403);
            }

            abort(403, 'You do not have permission to perform this action.');
        }

        return $next($request);
    }
}
