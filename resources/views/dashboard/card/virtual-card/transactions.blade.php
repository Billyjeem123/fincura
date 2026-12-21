@extends('dashboard.layout.sms')

@section('content')
    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">

                    <!-- Page Header -->
                    <div class="row mb-4">
                        <div class="col-md-6">
                            <div class="page-title-box">
                                <h1 class="page-title text-dark">Virtual Cards and Transactions</h1>
                                <p class="text-muted mb-0">Showing all virtual cards and their transactions for <strong>{{ $user->first_name }} {{ $user->last_name }}</strong></p>
                            </div>
                        </div>
                    </div>

                    <!-- Cards Section -->
                    <div class="row">
                        @forelse($cardsWithTransactions as $cardData)
                            <div class="col-12 mb-4">
                                <div class="card shadow-sm">
                                    <div class="card-header d-flex justify-content-between align-items-center bg-light">
                                        <div>
                                            <strong>Card ID:</strong> {{ $cardData['card']->card_id }}
                                            <span class="text-muted">| Balance: ₦{{ number_format($cardData['card']->balance ?? 0, 2) }}</span>
                                        </div>
                                        <div>
                                            <span class="badge bg-primary">{{ count($cardData['transactions'] ?? []) }} Transactions</span>
                                        </div>
                                    </div>

                                    <div class="card-body">
                                        @if(!empty($cardData['transactions']) && $cardData['transactions_success'])
                                            <div class="table-responsive">
                                                <table class="table table-bordered table-hover mb-0 align-middle">
                                                    <thead class="table-light">
                                                    <tr>
                                                        <th>Date</th>
                                                        <th>Reference</th>
                                                        <th>Amount ($)</th>
                                                        <th>Status</th>
                                                        <th>Description</th>
                                                        <th>Created At</th>
                                                    </tr>
                                                    </thead>
                                                    <tbody>
                                                    @foreach($cardData['transactions'] as $txn)
                                                        <tr>
                                                            <td>{{ isset($txn['date']) ? \Carbon\Carbon::parse($txn['date'])->format('d M Y H:i') : '-' }}</td>
                                                            <td>{{ $txn['reference'] ?? '-' }}</td>
                                                            <td class="text-end">${{ isset($txn['amount']) ? number_format($txn['amount'], 2) : '-' }}</td>
                                                            <td>{{ $txn['status'] ?? '-' }}</td>
                                                            <td>{{ $txn['narrative'] ?? '-' }}</td>
                                                            <td>{{ $txn['createdAt'] ?? '-' }}</td>
                                                        </tr>
                                                    @endforeach
                                                    </tbody>
                                                </table>
                                            </div>
                                        @else
                                            <p class="text-muted mb-0">{{ $cardData['message'] ?? 'No transactions found for this card.' }}</p>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        @empty
                            <div class="col-12">
                                <div class="alert alert-info text-center">
                                    No virtual cards found for this user.
                                </div>
                            </div>
                        @endforelse
                    </div>

                </div>
            </div>
        </div>
    </div>
@endsection
