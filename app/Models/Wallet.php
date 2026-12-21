<?php

namespace App\Models;

use App\Helpers\Utility;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class Wallet extends Model
{
    use HasFactory;

    protected $table = 'wallets';

    public $fillable = [
        'user_id',
        'amount',
        'locked_amount',
        'status',
        'has_exceeded_limit'
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }


    public static function getBalance(): float
    {
        $user = Auth::user();
        $wallet = self::where('user_id', $user->id)->first();
        if (!$wallet) {
            return 0.00;
        }
        return $wallet->amount;
    }

    public static function check_balance()
    {
        $user = Auth::user();
        $wallet = Wallet::where('user_id', $user->id)->first();
        if (!$wallet) {
            return 0;
        }
        return $wallet->amount;
    }


    public static function credit_recipient(float|string $amount, int $receiverId): ?float
    {
        $normalizedAmount = number_format((float) $amount, 2, '.', '');
        if (bccomp($normalizedAmount, '0.00', 2) <= 0) {
            throw new \InvalidArgumentException('Credit amount must be greater than zero.');
        }

        return DB::transaction(function () use ($normalizedAmount, $receiverId) {
            $wallet = self::where('user_id', $receiverId)->lockForUpdate()->first();

            if (!$wallet) {
                return null;
            }

            $currentBalance = number_format((float) $wallet->amount, 2, '.', '');
            $wallet->amount = bcadd($currentBalance, $normalizedAmount, 2);
            $wallet->save();

            return (float) $wallet->amount;
        });
    }


    public static function add_to_wallet(float|string $amount): ?float
    {
        $user = Auth::user();
        if (!$user) {
            return null;
        }

        return self::credit_recipient($amount, (int) $user->id);
    }


    public static function remove_From_wallet($amount): float
    {
        $user = Auth::user();
        $wallet = Wallet::where('user_id', $user->id)->first();

        if (!$wallet) {
            return 0.00;
        }

        try {
            $currentBalance = $wallet->amount;
        } catch (\Throwable $e) {
            return 0.00;
        }

        if ($currentBalance < $amount) {
            return $currentBalance; // return current balance if insufficient
        }

        try {
           // ReferralController::handleReferralBonus('downline_referral', $user);
        } catch (\Throwable $e) {
            // silently fail
        }

        $newBalance = $currentBalance - $amount;
        $wallet->amount = $newBalance;
        $wallet->save();

        return $newBalance;
    }


    public static function credit_user_wallet(float $amount, int $user_id): ?float
    {
        $wallet = self::where('user_id', $user_id)->first();

        if (!$wallet) {
            return null;
        }

        $wallet->amount += $amount;
        $wallet->save();

        return $wallet->amount;
    }


    public static function moneyInsideWallet()
    {
        return self::sum('amount');
    }

    public static  function moneyInsideLockedWallet()
    {
        return self::sum('locked_amount');
    }

    public static function totalLockedWallet()
    {
        return self::whereIn('status', ['suspended', 'locked'])->count();
    }





}
