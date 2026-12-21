<?php

namespace App\Http\Controllers\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\PlatformRevenue;
use App\Traits\CategorizesRevenueType;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;


class RevenueBillController extends Controller
{
    use CategorizesRevenueType;

    /**
     * Every status value that means "money actually moved / was earned".
     * Your vtpass rows use 'delivered', your redbiller (betting) rows use
     * 'successful' — the old code only ever checked 'delivered', which
     * silently excluded every betting transaction from revenue, profit,
     * the daily breakdown and the reconciliation figures.
     */
    protected array $successStatuses = ['delivered', 'successful'];

    public function index()
    {
        // ---------------------------------------------------------------
        // 1. Core top stats cards
        //    profit          = commission/discount you earn from the provider
        //    platform_charges = the extra markup you add on top for the user
        //    Both are real, separate columns — we never merge or overwrite one
        //    with the other, and we always sum only successful transactions
        //    for anything money-related.
        // ---------------------------------------------------------------
        $successful = PlatformRevenue::whereIn('status', $this->successStatuses);

        $stats = [
            'total_profit' => (clone $successful)->sum('profit'),
            'total_platform_charges' => (clone $successful)->sum('platform_charges'),
            'total_earnings' => (clone $successful)->sum('profit') + (clone $successful)->sum('platform_charges'),
            'total_revenue' => (clone $successful)->sum('amount'), // gross volume processed
            'total_transactions' => PlatformRevenue::count(),
            'successful_transactions' => (clone $successful)->count(),
        ];

        $stats['failed_transactions'] = $stats['total_transactions'] - $stats['successful_transactions'];
        $stats['success_rate'] = $stats['total_transactions'] > 0
            ? round(($stats['successful_transactions'] / $stats['total_transactions']) * 100, 1)
            : 0;
        $stats['average_transaction_value'] = $stats['successful_transactions'] > 0
            ? $stats['total_revenue'] / $stats['successful_transactions']
            : 0;

        // ---------------------------------------------------------------
        // 2. Timeframe summary cards (gross volume, successful txns only)
        // ---------------------------------------------------------------
        $now = Carbon::now();

        $stats['today_revenue'] = (clone $successful)
            ->whereDate('transaction_date', $now->toDateString())
            ->sum('amount');

        $stats['week_revenue'] = (clone $successful)
            ->whereBetween('transaction_date', [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()])
            ->sum('amount');

        $stats['month_revenue'] = (clone $successful)
            ->whereMonth('transaction_date', $now->month)
            ->whereYear('transaction_date', $now->year)
            ->sum('amount');

        $stats['year_revenue'] = (clone $successful)
            ->whereYear('transaction_date', $now->year)
            ->sum('amount');

        // ---------------------------------------------------------------
        // 3. Monthly Profit / Platform Charges / Revenue chart (last 12 months)
        // ---------------------------------------------------------------
        $monthlyData = PlatformRevenue::select(
            DB::raw("DATE_FORMAT(transaction_date, '%b %Y') as month"),
            DB::raw("SUM(CASE WHEN status IN ('delivered','successful') THEN profit ELSE 0 END) as total_profit"),
            DB::raw("SUM(CASE WHEN status IN ('delivered','successful') THEN platform_charges ELSE 0 END) as total_platform_charges"),
            DB::raw("SUM(CASE WHEN status IN ('delivered','successful') THEN amount ELSE 0 END) as total_revenue")
        )
            ->whereNotNull('transaction_date')
            ->groupBy('month')
            ->orderBy(DB::raw('MIN(transaction_date)'))
            ->take(12)
            ->get();

        $chartMonths = $monthlyData->pluck('month');
        $chartProfits = $monthlyData->pluck('total_profit');
        $chartPlatformCharges = $monthlyData->pluck('total_platform_charges');
        $chartRevenues = $monthlyData->pluck('total_revenue');

        // ---------------------------------------------------------------
        // 4. Revenue-by-service breakdown, driven by a single categorize()
        //    helper so the "type" column is bucketed the same way
        //    everywhere in this controller. Anything that doesn't match a
        //    known category now lands in "other" instead of being silently
        //    dropped from totals.
        // ---------------------------------------------------------------
        $serviceBreakdownRaw = (clone $successful)
            ->select(
                'type',
                DB::raw('SUM(amount) as total_revenue'),
                DB::raw('SUM(profit) as total_profit'),
                DB::raw('SUM(platform_charges) as total_platform_charges'),
                DB::raw('COUNT(*) as total_count')
            )
            ->groupBy('type')
            ->get();

        $services = array_fill_keys(array_keys($this->categoryLabels), 0.0);
        $serviceCounts = array_fill_keys(array_keys($this->categoryLabels), 0);
        $serviceProfit = array_fill_keys(array_keys($this->categoryLabels), 0.0);
        $serviceCharges = array_fill_keys(array_keys($this->categoryLabels), 0.0);

        foreach ($serviceBreakdownRaw as $item) {
            $key = $this->categorize($item->type);

            $services[$key] += (float)$item->total_revenue;
            $serviceCounts[$key] += (int)$item->total_count;
            $serviceProfit[$key] += (float)$item->total_profit;
            $serviceCharges[$key] += (float)$item->total_platform_charges;
        }

        // Drop "other" from the ranking if nothing landed there, keep it
        // in the raw arrays so the table can still show it if populated.
        $rankable = $services;
        if ($rankable['other'] == 0.0 && $serviceCounts['other'] == 0) {
            unset($rankable['other']);
        }
        arsort($rankable);

        $topPerforming = [];
        $rank = 1;
        foreach (array_keys($rankable) as $key) {
            $topPerforming[$rank] = [
                'key' => $key,
                'name' => $this->categoryLabels[$key],
                'revenue' => $services[$key],
                'profit' => $serviceProfit[$key],
                'charges' => $serviceCharges[$key],
                'count' => $serviceCounts[$key],
            ];
            $rank++;
        }

        // ---------------------------------------------------------------
        // 5. Provider performance table — grouped by the raw `type` value
        //    (not the bucketed category) so you can still see e.g.
        //    "Airtime Recharge" vs a future "Airtime Recharge (Bonus)"
        //    separately, but now with profit + platform_charges columns
        //    and using the correct success statuses.
        // ---------------------------------------------------------------
        $providerRows = (clone $successful)
            ->select(
                'type',
                DB::raw('SUM(amount) as total_revenue'),
                DB::raw('SUM(profit) as total_profit'),
                DB::raw('SUM(platform_charges) as total_platform_charges'),
                DB::raw('COUNT(*) as total_count')
            )
            ->groupBy('type')
            ->get();

        $providers = [];
        foreach ($providerRows as $row) {
            $displayName = $this->displayNameForType($row->type);

            $providers[$displayName] = [
                'revenue' => (float)$row->total_revenue,
                'profit' => (float)$row->total_profit,
                'charges' => (float)$row->total_platform_charges,
                'count' => (int)$row->total_count,
            ];
        }

        uasort($providers, fn($a, $b) => $b['revenue'] <=> $a['revenue']);

        // ---------------------------------------------------------------
        // 6. Daily aggregated breakdown (last 7 days), bucketed by category
        // ---------------------------------------------------------------
        $dailyLogRaw = (clone $successful)
            ->select(
                DB::raw('DATE(transaction_date) as raw_date'),
                DB::raw("DATE_FORMAT(transaction_date, '%b %d') as formatted_date"),
                'type',
                DB::raw('SUM(amount) as total_amount'),
                DB::raw('SUM(profit) as total_profit'),
                DB::raw('SUM(platform_charges) as total_platform_charges')
            )
            ->where('transaction_date', '>=', Carbon::now()->subDays(7))
            ->groupBy('raw_date', 'formatted_date', 'type')
            ->orderBy('raw_date', 'desc')
            ->get()
            ->groupBy('formatted_date');

        $dailyBreakdown = [];
        foreach ($dailyLogRaw as $date => $items) {
            $row = [
                'date' => $date,
                'airtime' => 0.0,
                'data' => 0.0,
                'electricity' => 0.0,
                'cable_tv' => 0.0,
                'betting' => 0.0,
                'education' => 0.0,
                'other' => 0.0,
                'profit' => 0.0,
                'charges' => 0.0,
                'total' => 0.0,
            ];

            foreach ($items as $item) {
                $key = $this->categorize($item->type);
                $row[$key] += (float)$item->total_amount;
                $row['profit'] += (float)$item->total_profit;
                $row['charges'] += (float)$item->total_platform_charges;
            }

            $row['total'] = $row['profit'] + $row['charges'];
            $dailyBreakdown[] = $row;
        }

        // ---------------------------------------------------------------
        // 7. SafeHaven reconciliation
        //    earned      = profit (provider discount) + platform_charges (your markup)
        //    transferred = the slice of that which has actually been settled out
        //    pending     = earned - transferred
        // ---------------------------------------------------------------
        $reconciliation = [
            'provider_discounts' => (float)(clone $successful)->sum('profit'),
            'platform_charges' => (float)(clone $successful)->sum('platform_charges'),
        ];

        $reconciliation['earned'] = $reconciliation['provider_discounts'] + $reconciliation['platform_charges'];

        $reconciliation['transferred'] = (float)(clone $successful)
            ->where('channel', 'settled')
            ->sum('platform_charges');

        $reconciliation['pending'] = $reconciliation['earned'] - $reconciliation['transferred'];

        return view('dashboard.revenues.index', compact(
            'stats',
            'chartMonths',
            'chartProfits',
            'chartPlatformCharges',
            'chartRevenues',
            'services',
            'serviceCounts',
            'serviceProfit',
            'serviceCharges',
            'topPerforming',
            'providers',
            'dailyBreakdown',
            'reconciliation'
        ));
    }

    /**
     * Clean display name for the provider/type table.
     */
    protected function displayNameForType(string $type): string
    {
        return match (strtolower($type)) {
            'airtime recharge' => 'Airtime Services',
            'data services' => 'Data Bundles',
            'electricity bill' => 'Electricity Utilities',
            'tv subscription' => 'Cable TV Networks',
            'betting_fund' => 'Betting & Gaming',
            default => ucfirst(str_replace(['_', '-'], ' ', $type)),
        };
    }

    /**
     * Server-side data source for the "Revenue Transactions Ledger"
     * DataTable. Now actually applies every filter the dashboard sends
     * (timeframe, service_category, provider, payment_status) instead of
     * silently ignoring everything but the date range.
     */
    public function getRevenueData(Request $request)
    {
        if (!$request->ajax()) {
            return response()->json(['error' => 'Invalid request'], 400);
        }

        $query = PlatformRevenue::with('user')->select('platform_revenues.*');

        // -----------------------------------------------------------
        // Date range: explicit start_date/end_date always win, since
        // they're what the "Custom Date Range" option and the raw
        // date pickers populate.
        // -----------------------------------------------------------
        if ($request->filled('start_date')) {
            $query->whereDate('transaction_date', '>=', $request->start_date);
        }

        if ($request->filled('end_date')) {
            $query->whereDate('transaction_date', '<=', $request->end_date);
        }

        // -----------------------------------------------------------
        // Timeframe preset — only applied when the user hasn't already
        // picked explicit start/end dates, so the two controls don't
        // fight each other.
        // -----------------------------------------------------------
        if ($request->filled('timeframe') && !$request->filled('start_date') && !$request->filled('end_date')) {
            $now = Carbon::now();

            switch ($request->timeframe) {
                case 'today':
                    $query->whereDate('transaction_date', $now->toDateString());
                    break;
                case 'yesterday':
                    $query->whereDate('transaction_date', $now->copy()->subDay()->toDateString());
                    break;
                case 'last_7_days':
                    $query->where('transaction_date', '>=', $now->copy()->subDays(7));
                    break;
                case 'last_30_days':
                    $query->where('transaction_date', '>=', $now->copy()->subDays(30));
                    break;
                case 'this_month':
                    $query->whereMonth('transaction_date', $now->month)
                        ->whereYear('transaction_date', $now->year);
                    break;
                case 'last_month':
                    $lastMonth = $now->copy()->subMonthNoOverflow();
                    $query->whereMonth('transaction_date', $lastMonth->month)
                        ->whereYear('transaction_date', $lastMonth->year);
                    break;
                case 'this_year':
                    $query->whereYear('transaction_date', $now->year);
                    break;
                // 'custom' is a no-op here: it just tells the frontend to
                // show the date pickers, the actual filtering happens
                // through start_date/end_date above.
            }
        }

        // -----------------------------------------------------------
        // Service category — bucketed the same way as the dashboard,
        // via the shared trait's keyword list, so "airtime" here always
        // means the same thing it means on the summary cards.
        // -----------------------------------------------------------
        if ($request->filled('service_category')) {
            $keywords = $this->keywordsForCategory($request->service_category);

            if (!empty($keywords)) {
                $query->where(function ($q) use ($keywords) {
                    foreach ($keywords as $keyword) {
                        $q->orWhere('type', 'like', $keyword);
                    }
                });
            } elseif ($request->service_category === 'other') {
                // "Other" means: matches none of the known category keywords.
                $allKeywords = collect(['airtime', 'data', 'electricity', 'cable_tv', 'betting', 'education'])
                    ->flatMap(fn($cat) => $this->keywordsForCategory($cat));

                $query->where(function ($q) use ($allKeywords) {
                    foreach ($allKeywords as $keyword) {
                        $q->where('type', 'not like', $keyword);
                    }
                });
            }
        }

        // -----------------------------------------------------------
        // Provider — this filters by the actual telco/biller name
        // (MTN, Airtel, DStv, GOtv, IKEDC, etc), which lives inside
        // product_name (e.g. "MTN Airtime VTU"), not in `type`.
        //
        // ASSUMPTION: I'm matching this against product_name. If you
        // actually want "Provider" to mean the aggregator/platform
        // column (vtpass vs redbiller), swap the line below to
        // ->where('platform', $request->provider) instead.
        // -----------------------------------------------------------
        if ($request->filled('provider')) {
            $query->where('product_name', 'like', '%' . $request->provider . '%');
        }

        // -----------------------------------------------------------
        // Payment status — 'successful' now included as a synonym for
        // "delivered", since your betting rows use that value instead.
        // -----------------------------------------------------------
        if ($request->filled('payment_status')) {
            switch (strtolower($request->payment_status)) {
                case 'successful':
                case 'delivered':
                    $query->whereIn('status', ['delivered', 'successful']);
                    break;
                case 'failed':
                    $query->whereIn('status', ['failed', 'error']);
                    break;
                case 'pending':
                    $query->where('status', 'pending');
                    break;
                default:
                    $query->where('status', $request->payment_status);
            }
        }

        return datatables()->of($query)
            ->addIndexColumn()
            ->editColumn('transaction_id', function ($rev) {
                return '<span class="badge bg-dark font-monospace">' . $rev->transaction_id . '</span>';
            })
            ->editColumn('product_name', function ($rev) {
                $userName = $rev->user ? $rev->user->first_name . ' ' . $rev->user->last_name : 'Guest';
                return "<strong>{$rev->product_name}</strong><br><small class='text-muted'>By: {$userName}</small>";
            })
            ->editColumn('amount', function ($rev) {
                return '₦' . number_format($rev->amount, 2);
            })
            ->editColumn('profit', function ($rev) {
                $color = $rev->profit > 0 ? 'text-success' : 'text-danger';
                return '<span class="' . $color . ' fw-bold">₦' . number_format($rev->profit, 2) . '</span>';
            })
            ->editColumn('platform_charges', function ($rev) {
                $color = $rev->platform_charges > 0 ? 'text-success' : 'text-danger';
                return '<span class="' . $color . ' fw-bold">₦' . number_format($rev->platform_charges, 2) . '</span>';
            })
            ->editColumn('status', function ($rev) {
                $status = strtolower($rev->status);
                $badge = in_array($status, ['delivered', 'completed', 'success', 'successful']) ? 'bg-success' : 'bg-danger';
                return '<span class="badge ' . $badge . ' px-2 py-1">' . ucfirst($status) . '</span>';
            })
            ->editColumn('transaction_date', function ($rev) {
                return [
                    'display' => $rev->transaction_date->format('d M, Y h:i A'),
                    'timestamp' => $rev->transaction_date->timestamp,
                ];
            })
            ->rawColumns(['transaction_id', 'product_name', 'profit', 'status', 'platform_charges'])
            ->make(true);
    }
}
