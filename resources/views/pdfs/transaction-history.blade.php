<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Transaction History Report</title>
    <style>
        /* PDF Optimized Styles - A4 Landscape */
        @page {
            size: A4 landscape;
            margin: 10mm 8mm;
        }

        :root {
            --primary-color: #1a73e8;
            --secondary-color: #e8f0fe;
            --text-primary: #202124;
            --text-secondary: #5f6368;
            --border-color: #dadce0;
            --page-bg: #f0f2f5;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Segoe UI', 'Roboto', Arial, sans-serif;
            font-size: 10pt;
            color: var(--text-primary);
            background: var(--page-bg);
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
            font-weight: 500;
        }

        .page {
            width: 100%;
            max-width: 277mm;
            margin: 0 auto;
            padding: 12px;
        }

        /* Header Card */
        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding-bottom: 15px;
            border-bottom: 4px solid var(--primary-color);
            margin-bottom: 20px;
            background: #fff;
            padding: 20px;
            border-radius: 8px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05);
        }

        .logo-section { display: flex; align-items: center; gap: 12px; }
        .logo { width: 45px; height: 45px; }
        .company-name { font-size: 18pt; font-weight: 800; color: var(--primary-color); }
        .report-title { font-size: 20pt; font-weight: 800; color: var(--text-primary); }
        .report-meta { font-size: 9pt; color: var(--text-secondary); margin-top: 4px; font-weight: 500; }

        /* Info Card */
        .info-section {
            background: #ffffff;
            border: 1px solid var(--border-color);
            border-radius: 8px;
            padding: 15px 20px;
            margin-bottom: 25px; /* Added more space before table */
            display: flex;
            gap: 35px;
            box-shadow: 0 1px 2px rgba(0,0,0,0.05);
        }

        .info-block { flex: 1; }
        .info-title { font-size: 10pt; font-weight: 800; color: var(--primary-color); margin-bottom: 8px; }
        .info-item { font-size: 9.5pt; line-height: 1.7; color: var(--text-primary); font-weight: 500; }
        .info-label { font-weight: 700; color: var(--text-secondary); display: inline-block; min-width: 110px; }

        .table-wrapper {
            width: 100%;
            overflow: visible;
        }

        table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0 8px; /* 8px gap between rows */
            font-size: 10pt;
            table-layout: fixed;
        }

        /* --- FIXED HEADER STYLES --- */
        thead th {
            /* CHANGED: Transparent background + Dark Text */
            background: transparent;
            color: #5f6368; /* Dark grey for readability */

            padding: 0 12px 10px 12px; /* Padding to sit nicely above the cards */
            text-align: left;
            font-weight: 800;
            font-size: 8.5pt;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            border: none;
        }

        /* Column Widths */
        th:nth-child(1), td:nth-child(1) { width: 11%; }
        th:nth-child(2), td:nth-child(2) { width: 14%; }
        th:nth-child(3), td:nth-child(3) { width: 7%; }
        th:nth-child(4), td:nth-child(4) { width: 10%; }
        th:nth-child(5), td:nth-child(5) { width: 12%; }
        th:nth-child(6), td:nth-child(6) { width: 12%; }
        th:nth-child(7), td:nth-child(7) { width: 11%; }
        th:nth-child(8), td:nth-child(8) { width: 23%; }

        /* Row Cards */
        tbody tr {
            box-shadow: 0 1px 2px rgba(0,0,0,0.08);
        }

        td {
            background-color: #ffffff;
            padding: 18px 12px; /* Generous padding */
            border: none;
            font-size: 9.5pt;
            vertical-align: middle;
            word-wrap: break-word;
            overflow: hidden;
            font-weight: 500;
        }

        /* Card Rounded Corners */
        td:first-child { border-top-left-radius: 8px; border-bottom-left-radius: 8px; }
        td:last-child { border-top-right-radius: 8px; border-bottom-right-radius: 8px; }

        /* Status Badges */
        .status-badge {
            display: inline-block;
            padding: 6px 4px;
            border-radius: 4px;
            font-size: 8pt;
            font-weight: 800;
            text-transform: uppercase;
            text-align: center;
            width: 100%;
            max-width: 95px;
            letter-spacing: 0.5px;
        }

        .status-success { background-color: #e6f4ea; color: #137333; border: 1px solid #81c995; }
        .status-failed { background-color: #fce8e6; color: #c5221f; border: 1px solid #f28b82; }
        .status-pending { background-color: #fef7e0; color: #b06000; border: 1px solid #fdd663; }
        .status-reversed { background-color: #e8f0fe; color: #1967d2; border: 1px solid #8ab4f8; }

        /* Data formatting */
        td:nth-child(4), td:nth-child(5), td:nth-child(6) {
            text-align: right;
            font-weight: 700;
            font-family: Arial, sans-serif;
        }

        td:nth-child(1) { font-family: monospace; color: var(--text-secondary); font-weight: 600; }
        td:nth-child(8) { font-family: monospace; font-size: 8.5pt; color: var(--text-secondary); font-weight: 600; }

        /* Footer */
        .footer {
            margin-top: 25px;
            padding: 15px;
            background: #fff;
            border-radius: 8px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .footer-left { font-size: 9.5pt; color: var(--text-secondary); font-weight: 600; }
        .transaction-count { font-weight: 800; color: var(--primary-color); font-size: 10pt; }
        .footer-right { text-align: right; font-size: 8.5pt; color: var(--text-secondary); font-style: italic; }

        .empty-state { text-align: center; padding: 30px; background: #fff; border-radius: 8px; color: #d93025; font-weight: 700; }

        @media print {
            body { background-color: #f0f2f5 !important; -webkit-print-color-adjust: exact; }
            .page { padding: 0; }
        }
    </style>
</head>
<body>
<div class="page">
    <div class="header">
        <div class="logo-section">
            <img src="{{ config('app.url') }}/logo.png" alt="Logo" class="logo">
            <div class="company-name">FinTech</div>
        </div>
        <div>
            <div class="report-title">Transaction History</div>
            <div class="report-meta">Generated: {{ $generated_at }}</div>
        </div>
    </div>

    <div class="info-section">
        <div class="info-block">
            <div class="info-title">Account Details</div>
            <div class="info-item">
                <span class="info-label">Account Holder:</span> {{ $user->first_name }} {{ $user->last_name }}
            </div>
            <div class="info-item">
                <span class="info-label">Email Address:</span> {{ $user->email }}
            </div>
            <div class="info-item">
                <span class="info-label">Address:</span> {{ $user->kyc->address ?? 'Not Provided' }}
            </div>
        </div>

        @if(!empty($filters))
            <div class="info-block">
                <div class="info-title">Applied Filters</div>
                @foreach($filters as $key => $value)
                    @if(!empty($value))
                        <div class="info-item">
                            <span class="info-label">{{ ucfirst(str_replace('_', ' ', $key)) }}:</span> {{ $value }}
                        </div>
                    @endif
                @endforeach
            </div>
        @endif
    </div>

    <div class="table-wrapper">
        <table>
            <thead>
            <tr>
                <th>Date & Time</th>
                <th>Service Type</th>
                <th>Type</th>
                <th>Amount</th>
                <th>Balance Before</th>
                <th>Balance After</th>
                <th>Status</th>
                <th>Transaction Reference</th>
            </tr>
            </thead>
            <tbody>
            @forelse($transactions as $transaction)
                @php
                    $statusClass = match(strtolower($transaction->status)) {
                        'successful', 'success' => 'status-success',
                        'failed' => 'status-failed',
                        'reversed' => 'status-reversed',
                        'refunded' => 'status-refunded',
                        default => 'status-pending',
                    };
                @endphp
                <tr>
                    <td>{{ $transaction->created_at->format('Y-m-d H:i:s') }}</td>
                    <td>{{ $transaction->service_type }}</td>
                    <td>{{ ucfirst($transaction->type) }}</td>
                    <td>{{ number_format($transaction->amount, 2) }}</td>
                    <td>{{ number_format($transaction->amount_before ?? 0, 2) }}</td>
                    <td>{{ number_format($transaction->amount_after ?? 0, 2) }}</td>
                    <td><span class="status-badge {{ $statusClass }}">{{ ucfirst($transaction->status) }}</span></td>
                    <td>{{ $transaction->transaction_reference ?? 'N/A' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="8" class="empty-state">
                        No transactions found for the specified period or filters.
                    </td>
                </tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <div class="footer">
        <div class="footer-left">
            <span class="transaction-count">{{ count($transactions) }}</span> transaction(s) listed
        </div>
        <div class="footer-right">
            Automatically generated report • Contact support for inquiries
        </div>
    </div>
</div>
</body>
</html>
