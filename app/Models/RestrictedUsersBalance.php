<?php

namespace App\Models;

use App\Helpers\Utility;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

class RestrictedUsersBalance extends Model
{
    use HasFactory;

    protected $table = 'restricted_users_balances';

    public $fillable = [
        'restricted_user_id',
        'amount',
        'locked_amount',
        'status',
        'has_exceeded_limit'
    ];

    public function restricted_users()
    {
        return $this->belongsTo(RestrictedUsers::class, 'restricted_user_id');
    }




}
