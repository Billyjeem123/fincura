<?php

namespace App\Services;

use App\Models\TransactionLog;
use App\Models\UsdtTransaction;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Collection;

class TransactionService
{

    public function getAllUserTransactions(array $filters = [], bool $paginate = true)
    {
        // Get TransactionLog records
        $transactionLogs = $this->getFilteredTransactionLogs($filters);

        // Get UsdtTransaction records
        $usdtTransactions = $this->getFilteredUsdtTransactions($filters);

        // Merge and sort by created_at
        $merged = $transactionLogs->concat($usdtTransactions)
            ->sortByDesc('created_at')
            ->values();

        if ($paginate) {
            return $this->paginateCollection($merged);
        }

        return $merged;
    }

    public function getUserTransactionById($id)
    {
        $userId = Auth::id();

        // Try to find in TransactionLog first
        $transaction = TransactionLog::where('user_id', $userId)
            ->where('id', $id)
            ->first();

        if ($transaction) {
            return $transaction;
        }

        // Try to find in UsdtTransaction
        $usdtTransaction = UsdtTransaction::whereHas('usdtWallet', function ($query) use ($userId) {
            $query->where('user_id', $userId);
        })->where('id', $id)->first();

        return $usdtTransaction;
    }

    public function getFilteredTransactionLogs(array $filters): Collection
    {
        $query = TransactionLog::where('user_id', Auth::id());

        if (!empty($filters['service_type'])) {
            $query->where('service_type', 'LIKE', '%' . $filters['service_type'] . '%');
        }

        if (!empty($filters['amount'])) {
            $query->where('amount', $filters['amount']);
        }

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['start_date'])) {
            $query->whereDate('created_at', '>=', $filters['start_date']);
        }

        if (!empty($filters['end_date'])) {
            $query->whereDate('created_at', '<=', $filters['end_date']);
        }

        if (!empty($filters['reference'])) {
            $query->where('transaction_reference', 'LIKE', '%' . $filters['reference'] . '%');
        }

        if (!empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }

        return $query->latest()->get();
    }

    protected function getFilteredUsdtTransactions(array $filters): Collection
    {
        $userId = Auth::id();

        $query = UsdtTransaction::whereHas('usdtWallet', function ($q) use ($userId) {
            $q->where('user_id', $userId);
        })->with('usdtWallet');

        if (!empty($filters['amount'])) {
            $query->where('amount', $filters['amount']);
        }

        if (!empty($filters['start_date'])) {
            $query->whereDate('created_at', '>=', $filters['start_date']);
        }

        if (!empty($filters['end_date'])) {
            $query->whereDate('created_at', '<=', $filters['end_date']);
        }

        if (!empty($filters['reference'])) {
            $query->where('reference', 'LIKE', '%' . $filters['reference'] . '%');
        }

        if (!empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }

        return $query->get();
    }

    protected function paginateCollection(Collection $collection, int $perPage = 10): array
    {
        $page = request()->get('page', 1);
        $total = $collection->count();

        $items = $collection->forPage($page, $perPage)->values();

        return [
            'data' => $items,
            'pagination' => [
                'total' => $total,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => (int) ceil($total / $perPage),
                'from' => (($page - 1) * $perPage) + 1,
                'to' => min($page * $perPage, $total),
            ]
        ];
    }


    public function getRecentExternalBankTransfers(): array
    {
        $transactions = TransactionLog::where('user_id', Auth::id())
            ->whereIn('status', ['successful', 'success'])
            ->latest()
            ->limit(5)
            ->get();

        return [
            'data' => $transactions
        ];
    }


}
