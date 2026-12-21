<?php

namespace App\Http\Controllers\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\PlatformRevenue;
use App\Models\TransactionLog;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PlatformRevenueController extends Controller
{
    protected array $successStatuses = ['delivered', 'successful', 'success'];

    /**
     * Canonical service categories. Keys are what the UI/filter dropdown
     * uses, values are just display labels.
     */
    protected array $categoryLabels = [
        'airtime'     => 'Airtime',
        'data'        => 'Data',
        'electricity' => 'Electricity',
        'cable_tv'    => 'Cable TV',
        'betting'     => 'Betting',
        'education'   => 'Education',
        'other'       => 'Other',
    ];

    public function index()
    {
        // Exclude migrated or skipped records from platform revenue calculations
        $successful = PlatformRevenue::whereIn('status', $this->successStatuses)
            ->where(function ($q) {
                $q->whereNull('fee_sweep_status')
                    ->orWhere('fee_sweep_status', '!=', 'skipped_no_fee');
            });

        $stats = [
            'total_profit'           => (clone $successful)->sum('profit'),
            'total_platform_charges' => (clone $successful)->sum('platform_charges'),
            'total_earnings'         => (clone $successful)->sum('profit') + (clone $successful)->sum('platform_charges'),
            'total_revenue'          => (clone $successful)->sum('amount'), // gross volume processed
            'total_transactions'     => PlatformRevenue::where(function ($q) {
                $q->whereNull('fee_sweep_status')
                    ->orWhere('fee_sweep_status', '!=', 'skipped_no_fee');
            })->count(),
            'successful_transactions' => (clone $successful)->count(),
        ];

        $stats['failed_transactions'] = $stats['total_transactions'] - $stats['successful_transactions'];
        $stats['success_rate'] = $stats['total_transactions'] > 0
            ? round(($stats['successful_transactions'] / $stats['total_transactions']) * 100, 1)
            : 0;
        $stats['average_transaction_value'] = $stats['successful_transactions'] > 0
            ? $stats['total_revenue'] / $stats['successful_transactions']
            : 0;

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

        $monthlyData = PlatformRevenue::select(
            DB::raw("DATE_FORMAT(transaction_date, '%b %Y') as month"),
            DB::raw("SUM(CASE WHEN status IN ('delivered','successful') THEN profit ELSE 0 END) as total_profit"),
            DB::raw("SUM(CASE WHEN status IN ('delivered','successful') THEN platform_charges ELSE 0 END) as total_platform_charges"),
            DB::raw("SUM(CASE WHEN status IN ('delivered','successful') THEN amount ELSE 0 END) as total_revenue")
        )
            ->whereNotNull('transaction_date')
            ->where(function ($q) {
                $q->whereNull('fee_sweep_status')
                    ->orWhere('fee_sweep_status', '!=', 'skipped_no_fee');
            })
            ->groupBy('month')
            ->orderBy(DB::raw('MIN(transaction_date)'))
            ->take(12)
            ->get();

        $chartMonths         = $monthlyData->pluck('month');
        $chartProfits        = $monthlyData->pluck('total_profit');
        $chartPlatformCharges = $monthlyData->pluck('total_platform_charges');
        $chartRevenues       = $monthlyData->pluck('total_revenue');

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

            $services[$key]       += (float) $item->total_revenue;
            $serviceCounts[$key]  += (int) $item->total_count;
            $serviceProfit[$key]  += (float) $item->total_profit;
            $serviceCharges[$key] += (float) $item->total_platform_charges;
        }

        $rankable = $services;
        if ($rankable['other'] == 0.0 && $serviceCounts['other'] == 0) {
            unset($rankable['other']);
        }
        arsort($rankable);

        $topPerforming = [];
        $rank = 1;
        foreach (array_keys($rankable) as $key) {
            $topPerforming[$rank] = [
                'key'      => $key,
                'name'     => $this->categoryLabels[$key],
                'revenue'  => $services[$key],
                'profit'   => $serviceProfit[$key],
                'charges'  => $serviceCharges[$key],
                'count'    => $serviceCounts[$key],
            ];
            $rank++;
        }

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
                'revenue'  => (float) $row->total_revenue,
                'profit'   => (float) $row->total_profit,
                'charges'  => (float) $row->total_platform_charges,
                'count'    => (int) $row->total_count,
            ];
        }

        uasort($providers, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);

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
                'date'        => $date,
                'airtime'     => 0.0,
                'data'        => 0.0,
                'electricity' => 0.0,
                'cable_tv'    => 0.0,
                'betting'     => 0.0,
                'education'   => 0.0,
                'other'       => 0.0,
                'profit'      => 0.0,
                'charges'     => 0.0,
                'total'       => 0.0,
            ];

            foreach ($items as $item) {
                $key = $this->categorize($item->type);
                $row[$key] += (float) $item->total_amount;
                $row['profit']  += (float) $item->total_profit;
                $row['charges'] += (float) $item->total_platform_charges;
            }

            $row['total'] = $row['profit'] + $row['charges'];
            $dailyBreakdown[] = $row;
        }

        $reconciliation = [
            'provider_discounts' => (float) (clone $successful)->sum('profit'),
            'platform_charges'   => (float) (clone $successful)->sum('platform_charges'),
        ];

        $reconciliation['earned'] = $reconciliation['provider_discounts'] + $reconciliation['platform_charges'];

        $reconciliation['transferred'] = (float) (clone $successful)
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

    protected function categorize(string $type): string
    {
        $t = strtolower($type);

        return match (true) {
            str_contains($t, 'airtime')                            => 'airtime',
            str_contains($t, 'data')                               => 'data',
            str_contains($t, 'electric') || str_contains($t, 'power') => 'electricity',
            str_contains($t, 'cable') || str_contains($t, 'tv')    => 'cable_tv',
            str_contains($t, 'bet') || str_contains($t, 'gaming') => 'betting',
            str_contains($t, 'edu') || str_contains($t, 'school') => 'education',
            default                                               => 'other',
        };
    }

    protected function displayNameForType(string $type): string
    {
        return match (strtolower($type)) {
            'airtime recharge' => 'Airtime Services',
            'data services'    => 'Data Bundles',
            'electricity bill' => 'Electricity Utilities',
            'tv subscription'  => 'Cable TV Networks',
            'betting_fund'     => 'Betting & Gaming',
            default            => ucfirst(str_replace(['_', '-'], ' ', $type)),
        };
    }

    public function getRevenueData001(Request $request)
    {
        if ($request->ajax()) {
            $query = PlatformRevenue::with('user')
                ->where(function ($q) {
                    $q->whereNull('fee_sweep_status')
                        ->orWhere('fee_sweep_status', '!=', 'skipped_no_fee');
                })
                ->select('platform_revenues.*');

            if ($request->filled('start_date')) {
                $query->whereDate('transaction_date', '>=', $request->start_date);
            }

            if ($request->filled('end_date')) {
                $query->whereDate('transaction_date', '<=', $request->end_date);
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
                ->editColumn('platform_revenue', function ($rev) {
                    $color = $rev->platform_charges > 0 ? 'text-success' : 'text-danger';
                    return '<span class="' . $color . ' fw-bold">₦' . number_format($rev->platform_charges, 2) . '</span>';
                })
                ->editColumn('status', function ($rev) {
                    $status = strtolower($rev->status);
                    $badge = in_array($status, ['delivered', 'completed', 'success']) ? 'bg-success' : 'bg-danger';
                    return '<span class="badge ' . $badge . ' px-2 py-1">' . ucfirst($status) . '</span>';
                })
                ->editColumn('transaction_date', function ($rev) {
                    return [
                        'display' => $rev->transaction_date->format('d M, Y h:i A'),
                        'timestamp' => $rev->transaction_date->timestamp
                    ];
                })
                ->rawColumns(['transaction_id', 'product_name', 'profit', 'status', 'platform_revenue'])
                ->make(true);
        }
    }

    public function getRevenueData(Request $request)
    {
        if (! $request->ajax()) {
            return response()->json(['error' => 'Invalid request'], 400);
        }

        $query = PlatformRevenue::with('user')
            ->where(function ($q) {
                $q->whereNull('fee_sweep_status')
                    ->orWhere('fee_sweep_status', '!=', 'skipped_no_fee');
            })
            ->select('platform_revenues.*');

        if ($request->filled('start_date')) {
            $query->whereDate('transaction_date', '>=', $request->start_date);
        }

        if ($request->filled('end_date')) {
            $query->whereDate('transaction_date', '<=', $request->end_date);
        }

        if ($request->filled('timeframe') && ! $request->filled('start_date') && ! $request->filled('end_date')) {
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
            }
        }

        if ($request->filled('service_category')) {
            $keywords = $this->keywordsForCategory($request->service_category);

            if (! empty($keywords)) {
                $query->where(function ($q) use ($keywords) {
                    foreach ($keywords as $keyword) {
                        $q->orWhere('type', 'like', $keyword);
                    }
                });
            } elseif ($request->service_category === 'other') {
                $allKeywords = collect(['airtime', 'data', 'electricity', 'cable_tv', 'betting', 'education'])
                    ->flatMap(fn ($cat) => $this->keywordsForCategory($cat));

                $query->where(function ($q) use ($allKeywords) {
                    foreach ($allKeywords as $keyword) {
                        $q->where('type', 'not like', $keyword);
                    }
                });
            }
        }

        if ($request->filled('provider')) {
            $query->where('product_name', 'like', '%' . $request->provider . '%');
        }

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


    public function transactionRevenue()
    {
        $categories = ['external_bank_transfer', 'deposit', 'external_bank_deposit'];
        $successStatuses = ['success', 'successful'];

        // Aggregate total volume and total charges properly from transaction_logs
        $metrics = TransactionLog::from('transaction_logs')
            ->whereIn('transaction_logs.category', $categories)
            ->where(function ($q) {
                $q->whereNull('transaction_logs.fee_sweep_status')
                    ->orWhere('transaction_logs.fee_sweep_status', '!=', 'skipped_no_fee');
            })
            ->selectRaw("
                SUM(transaction_logs.amount) as total_volume,
                SUM(COALESCE(transaction_logs.charges, 0)) as total_charges,
                COUNT(DISTINCT transaction_logs.id) as total_count,
                COUNT(DISTINCT CASE
                    WHEN transaction_logs.status IN (?, ?)
                    THEN transaction_logs.id
                END) as successful_count
            ", array_merge($successStatuses))
            ->first();

        $stats = [
            'total_charges'    => (float) ($metrics->total_charges ?? 0),
            'total_volume'     => (float) ($metrics->total_volume ?? 0),
            'successful_count' => (int) ($metrics->successful_count ?? 0),
            'total_count'      => (int) ($metrics->total_count ?? 0),
        ];

        // Monthly trend for chart
        $monthlyData = TransactionLog::from('transaction_logs')
            ->whereIn('transaction_logs.category', $categories)
            ->whereIn('transaction_logs.status', $successStatuses)
            ->where(function ($q) {
                $q->whereNull('transaction_logs.fee_sweep_status')
                    ->orWhere('transaction_logs.fee_sweep_status', '!=', 'skipped_no_fee');
            })
            ->selectRaw("
                DATE_FORMAT(transaction_logs.created_at, '%b %Y') as month,
                MIN(transaction_logs.created_at) as min_date,
                SUM(transaction_logs.amount) as total_volume,
                SUM(COALESCE(transaction_logs.charges, 0)) as total_charges
            ")
            ->groupBy('month')
            ->orderBy('min_date')
            ->take(12)
            ->get();

        return view('dashboard.revenues.transaction-revenue', [
            'stats'        => $stats,
            'chartMonths'  => $monthlyData->pluck('month'),
            'chartCharges' => $monthlyData->pluck('total_charges')->map(fn($v) => (float)$v),
            'chartVolume'  => $monthlyData->pluck('total_volume')->map(fn($v) => (float)$v),
        ]);
    }

    public function TransactionRevenueData(Request $request)
    {
        $successStatuses = ['success', 'successful'];

        if ($request->ajax()) {
            $categories = ['external_bank_transfer', 'deposit', 'external_bank_deposit'];

            $query = TransactionLog::with(['user'])
                ->whereIn('category', $categories)
                ->whereIn('status', $successStatuses)
                ->where(function ($q) {
                    $q->whereNull('fee_sweep_status')
                        ->orWhere('fee_sweep_status', '!=', 'skipped_no_fee');
                });

            if ($request->filled('start_date')) {
                $query->whereDate('created_at', '>=', $request->start_date);
            }
            if ($request->filled('end_date')) {
                $query->whereDate('created_at', '<=', $request->end_date);
            }

            return datatables()->of($query)
                ->addIndexColumn()
                ->editColumn('transaction_reference', function ($log) {
                    return '<span class="badge bg-dark font-monospace">' . $log->transaction_reference . '</span>';
                })
                ->editColumn('user', function ($log) {
                    $name = $log->user ? $log->user->first_name . ' ' . $log->user->last_name : 'N/A';
                    return "<strong>$name</strong><br><small class='text-muted'>ID: {$log->user_id}</small>";
                })
                ->editColumn('amount', function ($log) {
                    return '₦' . number_format($log->amount, 2);
                })
                ->editColumn('charges', function ($log) {
                    $fee = $log->charges ?? 0;
                    return '<span class="text-primary fw-bold">₦' . number_format($fee, 2) . '</span>';
                })
                ->editColumn('category', function ($log) {
                    return '<span class="badge bg-info text-capitalize">' . str_replace('_', ' ', $log->category) . '</span>';
                })
                ->editColumn('status', function ($log) {
                    $badge = in_array(strtolower($log->status), ['success', 'successful'])
                        ? 'bg-success'
                        : 'bg-warning';
                    return '<span class="badge ' . $badge . '">' . ucfirst($log->status) . '</span>';
                })
                ->editColumn('created_at', function ($log) {
                    return $log->created_at->format('d M, Y h:i A');
                })
                ->rawColumns(['transaction_reference', 'user', 'charges', 'category', 'status'])
                ->make(true);
        }
    }

    public function virtualCardRevenue()
    {
        $categories = ['virtual_card_funding', 'virtual_card_withdrawal'];
        $success = ['success', 'successful'];

        $statsNgn = [
            'earnings' => TransactionLog::whereIn('category', $categories)
                ->whereIn('status', $success)
                ->where('currency', 'NGN')
                ->where(function ($q) {
                    $q->whereNull('fee_sweep_status')->orWhere('fee_sweep_status', '!=', 'skipped_no_fee');
                })->sum('charges'),
            'volume' => TransactionLog::whereIn('category', $categories)
                ->whereIn('status', $success)
                ->where('currency', 'NGN')
                ->where(function ($q) {
                    $q->whereNull('fee_sweep_status')->orWhere('fee_sweep_status', '!=', 'skipped_no_fee');
                })->sum('amount'),
            'count' => TransactionLog::whereIn('category', $categories)
                ->whereIn('status', $success)
                ->where('currency', 'NGN')
                ->where(function ($q) {
                    $q->whereNull('fee_sweep_status')->orWhere('fee_sweep_status', '!=', 'skipped_no_fee');
                })->count(),
        ];

        $statsUsd = [
            'earnings' => TransactionLog::whereIn('category', $categories)
                ->whereIn('status', $success)
                ->where('currency', 'USD')
                ->where(function ($q) {
                    $q->whereNull('fee_sweep_status')->orWhere('fee_sweep_status', '!=', 'skipped_no_fee');
                })->sum('charges'),
            'volume' => TransactionLog::whereIn('category', $categories)
                ->whereIn('status', $success)
                ->where('currency', 'USD')
                ->where(function ($q) {
                    $q->whereNull('fee_sweep_status')->orWhere('fee_sweep_status', '!=', 'skipped_no_fee');
                })->sum('amount'),
            'count' => TransactionLog::whereIn('category', $categories)
                ->whereIn('status', $success)
                ->where('currency', 'USD')
                ->where(function ($q) {
                    $q->whereNull('fee_sweep_status')->orWhere('fee_sweep_status', '!=', 'skipped_no_fee');
                })->count(),
        ];

        $monthlyData = TransactionLog::select(
            DB::raw("DATE_FORMAT(created_at, '%b %Y') as month"),
            DB::raw("SUM(CASE WHEN currency = 'NGN' THEN charges ELSE 0 END) as ngn_earnings"),
            DB::raw("SUM(CASE WHEN currency = 'USD' THEN charges ELSE 0 END) as usd_earnings")
        )
            ->whereIn('category', $categories)
            ->whereIn('status', $success)
            ->where(function ($q) {
                $q->whereNull('fee_sweep_status')
                    ->orWhere('fee_sweep_status', '!=', 'skipped_no_fee');
            })
            ->groupBy('month')
            ->orderBy(DB::raw("MIN(created_at)"))
            ->get();

        return view('dashboard.revenues.virtual-revenue', [
            'statsNgn'    => $statsNgn,
            'statsUsd'    => $statsUsd,
            'chartMonths' => $monthlyData->pluck('month'),
            'chartNgn'    => $monthlyData->pluck('ngn_earnings'),
            'chartUsd'    => $monthlyData->pluck('usd_earnings'),
        ]);
    }

    public function virtualCardData(Request $request)
    {
        if ($request->ajax()) {
            $categories = ['virtual_card_funding', 'virtual_card_withdrawal'];
            $query = TransactionLog::with('user')
                ->whereIn('category', $categories)
                ->where(function ($q) {
                    $q->whereNull('fee_sweep_status')
                        ->orWhere('fee_sweep_status', '!=', 'skipped_no_fee');
                });

            if ($request->filled('currency')) {
                $query->where('currency', $request->currency);
            }

            return datatables()->of($query)
                ->addIndexColumn()
                ->editColumn('user', function ($log) {
                    $name = $log->user ? $log->user->first_name : 'Guest';
                    return "<strong>$name</strong>";
                })
                ->editColumn('amount', function ($log) {
                    $symbol = $log->currency === 'USD' ? '$' : '₦';
                    return $symbol . number_format($log->amount, 2);
                })
                ->editColumn('charges', function ($log) {
                    $symbol = $log->currency === 'USD' ? '$' : '₦';
                    return '<span class="text-primary fw-bold">' . $symbol . number_format($log->charges, 2) . '</span>';
                })
                ->editColumn('status', function ($log) {
                    $badge = in_array(strtolower($log->status), ['success', 'successful']) ? 'bg-success' : 'bg-warning';
                    return '<span class="badge ' . $badge . '">' . ucfirst($log->status) . '</span>';
                })
                ->rawColumns(['user', 'charges', 'status'])
                ->make(true);
        }
    }
}
