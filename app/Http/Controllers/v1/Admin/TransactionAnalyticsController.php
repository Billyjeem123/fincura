<?php

namespace App\Http\Controllers\v1\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class TransactionAnalyticsController extends Controller
{
    public function index(Request $request)
    {
        $range = $request->get('range', '30_days');
        $startDate = match ($range) {
            '7_days' => Carbon::now()->subDays(7),
            '30_days' => Carbon::now()->subDays(30),
            '6_months' => Carbon::now()->subMonths(6),
            '1_year' => Carbon::now()->subYear(),
            default => Carbon::now()->subDays(30),
        };

        // Reusable base query excluding specified fee sweep statuses
        $baseQuery = DB::table('transaction_logs')
            ->where('created_at', '>=', $startDate)
            ->whereNotIn('fee_sweep_status', ['skipped_auto_sweep', 'skipped_no_fee', 'pending']);

        // KPI Summary Metrics
        $totalVolume = (clone $baseQuery)
            ->whereIn('status', ['successful', 'success'])
            ->sum('amount');

        $totalCharges = (clone $baseQuery)
            ->whereIn('status', ['successful', 'success'])
            ->sum('charges');

        $totalCount = (clone $baseQuery)
            ->count();

        $successCount = (clone $baseQuery)
            ->whereIn('status', ['successful', 'success'])
            ->count();

        $successRate = $totalCount > 0 ? round(($successCount / $totalCount) * 100, 2) : 0;
        $avgAmount = $successCount > 0 ? round($totalVolume / $successCount, 2) : 0;

        // Time Series Trends (Daily/Monthly aggregation)
        $timeFormat = in_array($range, ['6_months', '1_year']) ? '%Y-%m' : '%Y-%m-%d';

        $trends = (clone $baseQuery)
            ->select(
                DB::raw("DATE_FORMAT(created_at, '{$timeFormat}') as date"),
                DB::raw("SUM(CASE WHEN status = 'successful' THEN amount ELSE 0 END) as total_volume"),
                DB::raw("SUM(CASE WHEN status = 'successful' THEN charges ELSE 0 END) as total_revenue"),
                DB::raw("COUNT(id) as total_tx"),
                DB::raw("SUM(CASE WHEN status = 'successful' THEN 1 ELSE 0 END) as successful_tx")
            )
            ->groupBy('date')
            ->orderBy('date', 'ASC')
            ->get();

        // Volume breakdown by Provider (e.g., VTPass, Xpress, SafeHaven, etc.)
        $providerBreakdown = (clone $baseQuery)
            ->select(
                DB::raw("COALESCE(provider, 'Direct') as provider_name"),
                DB::raw("COUNT(id) as count"),
                DB::raw("SUM(CASE WHEN status = 'successful' THEN amount ELSE 0 END) as total_amount")
            )
            ->groupBy('provider_name')
            ->orderByDesc('total_amount')
            ->get();

        // Service Type / Category Performance
        $categoryBreakdown = (clone $baseQuery)
            ->select(
                DB::raw("COALESCE(category, service_type, 'General') as category_name"),
                DB::raw("COUNT(id) as count"),
                DB::raw("SUM(CASE WHEN status IN ('success', 'successful') THEN amount ELSE 0 END) as volume"),
                DB::raw("SUM(CASE WHEN status IN ('success', 'successful') THEN charges ELSE 0 END) as charges_earned")
            )
            ->groupBy('category_name')
            ->orderByDesc('volume')
            ->limit(6)
            ->get();

        return view('dashboard.report.transaction_analytics', compact(
            'totalVolume',
            'totalCharges',
            'totalCount',
            'successRate',
            'avgAmount',
            'trends',
            'providerBreakdown',
            'categoryBreakdown',
            'range'
        ));
    }
}
