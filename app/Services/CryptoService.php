<?php

namespace App\Services;

use App\Http\Resources\CryptoProviderResource;
use App\Models\CryptoProvider;
use App\Models\CryptoTransaction;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CryptoService
{

    public function fetchAllProviders(?string $search = null)
    {
        $providers = CryptoProvider::query()
            ->select('id', 'name', 'image', 'qr_code', 'wallet_address', 'rate', 'network', 'symbol', 'minimum_amount')
            ->when($search, function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('wallet_address', 'like', "%{$search}%")
                        ->orWhere('rate', 'like', "%{$search}%");
                });
            })
            ->get();

        return CryptoProviderResource::collection($providers);
    }

    public function fetchSingleProvider($id): CryptoProviderResource
    {
        $provider = CryptoProvider::findOrFail($id);
        return new CryptoProviderResource($provider);
    }


    public function processSellOrder(array $validatedData, $userId)
    {


        return DB::transaction(function () use ($validatedData, $userId) {

            // 1. Get the provider to access the current rate
            $provider = CryptoProvider::findOrFail($validatedData['provider_id']);
            $expectedPayout = $validatedData['amount'] * $provider->rate;


            // 4. Create the Transaction Record
            $transaction = CryptoTransaction::create([
                'user_id'         => $userId,
                'provider_id'     => $provider->id,
                'amount_usd'      => $validatedData['amount'],
                'rate_at_time'    => $provider->rate,
                'expected_naira'  => $expectedPayout,
                'proof_image'     => $validatedData['proof'],
                'transaction_hash'=> $validatedData['hash'] ?? null,
                'status'          => 'pending', // Waiting for Admin to verify
            ]);

            // 5. Log the Activity (Optional)

            return $transaction;
        });
    }

    /**
     * Get aggregated stats and recent transactions for the user dashboard
     */
    public function getCryptoDashboardData(int $userId): array
    {
        // 1. Get Aggregated Financial Stats
        $stats = CryptoTransaction::where('user_id', $userId)
            ->where('status', 'approved')
            ->selectRaw('
            SUM(expected_naira) as total_fiat_earned,
            COUNT(*) as total_transactions,
            SUM(CASE WHEN MONTH(created_at) = MONTH(CURRENT_DATE()) AND YEAR(created_at) = YEAR(CURRENT_DATE())
                THEN expected_naira ELSE 0 END) as monthly_earnings
        ')
            ->first();

        // 2. Fetch Active Sells (Pending/Processing)
        $activeSells = CryptoTransaction::with('provider')
            ->where('user_id', $userId)
            ->whereIn('status', ['pending', 'processing'])
            ->latest()
            ->get();

        // 3. Fetch Recent History (Latest 10)
        $recentHistory = CryptoTransaction::with('provider')
            ->where('user_id', $userId)
            ->latest()
            ->limit(10)
            ->get();

        // 4. Return transformed data structure
        return [
            'summary' => [
                'total_earned_naira' => (float) ($stats->total_fiat_earned ?? 0),
                'total_transactions' => (int) ($stats->total_transactions ?? 0),
                'this_month_naira'   => (float) ($stats->monthly_earnings ?? 0),
                'currency'           => '₦'
            ],
            'active_sells' => $activeSells->map(fn($trx) => $this->formatTransactionForApi($trx)),
            'recent_history' => $recentHistory->map(fn($trx) => $this->formatTransactionForApi($trx)),
        ];
    }

    /**
     * Format individual transaction and transform image paths to absolute URLs
     */
    private function formatTransactionForApi($trx): array
    {
        return [
            'id'             => $trx->id,
            'amount_usd'     => (float) $trx->amount_usd,
            'expected_naira' => (float) $trx->expected_naira,
            'status'         => $trx->status,
            'created_at' => $trx->created_at->format("M d 'y"),
            'provider'       => [
                'name'     => $trx->provider->name,
                'network'  => $trx->provider->network,
                'symbol'  => $trx->provider->symbol,
                'image'    => $trx->provider->image ? url(Storage::url($trx->provider->image)) : null,
            ]
        ];
    }

    /**
     * Get a single crypto transaction by ID
     */
    public function getUserCryptoTransactionById($id)
    {
        return CryptoTransaction::with('provider')
            ->where('user_id', Auth::id())
            ->where('id', $id)
            ->first();
    }

    /**
     * Get filtered and paginated crypto transactions
     */
    public function getAllUserCryptoTransactions(array $filters = []): array
    {
        $query = CryptoTransaction::with('provider')
            ->where('user_id', Auth::id());

        // Filter by Status (Pending, Approved, Declined)
        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        // Filter by Asset (Provider Name)
        if (!empty($filters['provider_id'])) {
            $query->where('provider_id', $filters['provider_id']);
        }

        // Date Range Filters
        if (!empty($filters['start_date'])) {
            $query->whereDate('created_at', '>=', $filters['start_date']);
        }

        if (!empty($filters['end_date'])) {
            $query->whereDate('created_at', '<=', $filters['end_date']);
        }

        // Standard pagination
        $paginated = $query->latest()->paginate($filters['per_page'] ?? 10);

        return [
            'data' => $paginated->getCollection(),
            'pagination' => [
                'total' => $paginated->total(),
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
            ]
        ];
    }
}
