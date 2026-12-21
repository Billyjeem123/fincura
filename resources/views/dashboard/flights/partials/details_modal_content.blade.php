@php
    $data = $responseData['data'] ?? [];
    $bookingSummary = $data['FlightBookingSummary'] ?? [];
    $travellers = $bookingSummary['TravellerDetails'] ?? ($booking?->passengers ?? []);
    $flightModels = $bookingSummary['FlightSummaryModel']['FlightCombination']['FlightModels'] ?? [];
    $pnr = $booking?->pnr_number ?? ($flightDetails['pnr_number'] ?? ($bookingSummary['PnrReferenceNumber'] ?? 'N/A'));

    // Debit transaction values
    $charges = $txLog->charges ?? 0.00;
    $amountBefore = $txLog->amount_before ?? ($logPayload['amount_before'] ?? 'N/A');
    $amountAfter = $txLog->amount_after ?? ($logPayload['amount_after'] ?? 'N/A');
    $totalDebited = $txLog ? ((float) $txLog->amount + (float) $charges) : (float) $flight->amount;

    $providerPaymentStatus = $booking?->provider_payment_status ?? 'unknown';
    $ticketingStatus = $booking?->ticketing_status ?? 'unknown';
    $ticketNumbers = is_array($booking?->ticket_numbers) ? $booking->ticket_numbers : [];
    $sweepStatus = $txLog?->fee_sweep_status ?? 'N/A';
    $sweepRef = $txLog?->fee_sweep_reference ?? 'N/A';
    $sweepError = $txLog?->fee_sweep_error ?? null;
    $refundPayload = $refundLog && is_array($refundLog->payload) ? $refundLog->payload : [];
@endphp

<div class="modal-header bg-light">
    <h5 class="modal-title text-dark">Flight Details - Booking #{{ $flight->reference }}</h5>
    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<div class="modal-body p-4">

    <!-- Top Summary Grid -->
    <div class="row mb-3">
        <div class="col-md-3 mb-2">
            <small class="text-muted d-block fw-semibold">PNR Reference</small>
            <span class="fs-5 fw-bold text-primary">{{ $pnr }}</span>
        </div>
        <div class="col-md-3 mb-2">
            <small class="text-muted d-block fw-semibold">Total Charged</small>
            <span class="fs-5 fw-bold text-dark">₦{{ number_format($totalDebited, 2) }}</span>
        </div>
        <div class="col-md-3 mb-2">
            <small class="text-muted d-block fw-semibold">Overall Status</small>
            <span class="badge {{ strtolower($flight->status) === 'confirmed' ? 'bg-success' : (strtolower($flight->status) === 'paid_ticketing_pending' ? 'bg-info text-dark' : (strtolower($flight->status) === 'needs_reconciliation' ? 'bg-warning text-dark' : 'bg-danger')) }} fs-6">
                {{ strtoupper(str_replace('_', ' ', $flight->status)) }}
            </span>
        </div>
        <div class="col-md-3 mb-2">
            <small class="text-muted d-block fw-semibold">Booking Date</small>
            <span class="fw-semibold text-dark">{{ $flight->created_at ? date('d M Y, H:i', strtotime($flight->created_at)) : 'N/A' }}</span>
        </div>
    </div>

    <!-- 4-Axis Independent Financial & Fulfillment Lifecycle -->
    <div class="card border-primary mb-4">
        <div class="card-header bg-light py-2">
            <h6 class="fw-bold text-dark mb-0"><i class="uil-shield-check me-1"></i> Financial &amp; Fulfillment Lifecycle</h6>
        </div>
        <div class="card-body p-3">
            <div class="row g-3">
                <div class="col-md-3 border-end">
                    <small class="text-muted d-block fw-semibold">1. Customer Payment</small>
                    <span class="badge {{ in_array(strtolower((string) ($txLog?->status ?? '')), ['successful', 'success']) ? 'bg-success' : 'bg-warning text-dark' }} mt-1">
                        {{ strtoupper(str_replace('_', ' ', (string) ($txLog?->status ?? 'N/A'))) }}
                    </span>
                    <div class="small text-muted mt-1">TX ID: {{ $txLog ? '#' . $txLog->id : 'N/A' }}</div>
                </div>
                <div class="col-md-3 border-end">
                    <small class="text-muted d-block fw-semibold">2. Wakanow Payment</small>
                    <span class="badge {{ $providerPaymentStatus === 'paid' ? 'bg-success' : ($providerPaymentStatus === 'unknown_timeout' ? 'bg-warning text-dark' : ($providerPaymentStatus === 'refunded' ? 'bg-secondary' : 'bg-danger')) }} mt-1">
                        {{ strtoupper(str_replace('_', ' ', $providerPaymentStatus)) }}
                    </span>
                    <div class="small text-muted mt-1">
                        Paid At: {{ $booking?->provider_paid_at ? $booking->provider_paid_at->format('d M Y H:i') : 'N/A' }}
                    </div>
                </div>
                <div class="col-md-3 border-end">
                    <small class="text-muted d-block fw-semibold">3. Ticket Issuance</small>
                    <span class="badge {{ $ticketingStatus === 'issued' ? 'bg-success' : ($ticketingStatus === 'manual_ticketing_required' ? 'bg-info text-dark' : 'bg-secondary') }} mt-1">
                        {{ strtoupper(str_replace('_', ' ', $ticketingStatus)) }}
                    </span>
                    <div class="small text-muted mt-1">
                        Tickets: {{ count($ticketNumbers) > 0 ? implode(', ', $ticketNumbers) : 'None recorded' }}
                    </div>
                </div>
                <div class="col-md-3">
                    <small class="text-muted d-block fw-semibold">4. SafeHaven Settlement</small>
                    <span class="badge {{ in_array(strtolower($sweepStatus), ['completed', 'completed_ngn', 'skipped_auto_sweep', 'skipped_no_fee']) ? 'bg-success' : (strtolower($sweepStatus) === 'skipped_refunded' ? 'bg-secondary' : 'bg-danger') }} mt-1">
                        {{ strtoupper(str_replace('_', ' ', $sweepStatus)) }}
                    </span>
                    <div class="small text-muted mt-1">Ref: {{ $sweepRef }}</div>
                </div>
            </div>

            @if(!empty($sweepError))
                <div class="alert alert-danger py-2 px-3 mt-3 mb-0 small">
                    <strong>Settlement Error:</strong> {{ $sweepError }}
                </div>
            @endif

            @if(!empty($booking?->provider_verification_notes))
                <div class="alert alert-secondary py-2 px-3 mt-2 mb-0 small">
                    <strong>Verification Notes:</strong> {{ $booking->provider_verification_notes }}
                </div>
            @endif

            @if($refundLog)
                <div class="alert alert-info py-2 px-3 mt-2 mb-0 small">
                    <strong>Refund Issued (TX #{{ $refundLog->id }}):</strong>
                    ₦{{ number_format((float) $refundLog->amount, 2) }} |
                    Mode: <code>{{ $refundPayload['accounting_mode'] ?? 'N/A' }}</code> |
                    Provider Ref: <code>{{ $refundPayload['provider_refund_reference'] ?? 'N/A' }}</code>
                    @if(!empty($refundPayload['requires_revenue_clawback']))
                        <span class="badge bg-warning text-dark ms-1">Revenue Clawback Required</span>
                    @endif
                </div>
            @endif
        </div>
    </div>

    <!-- Admin Operations Panel -->
    @if($booking)
        <div id="admin-flight-action-feedback" class="mb-3"></div>

        @if($providerPaymentStatus === 'unknown_timeout' || strtolower($flight->status) === 'needs_reconciliation')
            <div class="alert alert-warning mb-4">
                <strong>Reconciliation Required:</strong> Wakanow returned an ambiguous/timeout response. Customer funds are safely preserved.
                Verify payment status directly in the Wakanow B2B portal before marking paid or issuing a refund.
            </div>
        @endif

        @if($providerPaymentStatus === 'paid' && $ticketingStatus === 'manual_ticketing_required')
            <div class="card border-info mb-4">
                <div class="card-header bg-info bg-opacity-10 py-2">
                    <h6 class="fw-bold text-dark mb-0">Complete Manual Ticketing (Wakanow)</h6>
                </div>
                <div class="card-body">
                    <form id="admin-mark-ticketed-form" data-flight-id="{{ $flight->id }}">
                        <div class="row g-2 align-items-end">
                            <div class="col-md-5">
                                <label class="form-label small fw-semibold">Issued E-Ticket Number(s) (comma-separated)</label>
                                <input type="text" name="ticket_numbers" class="form-control form-control-sm" placeholder="e.g. 570 2303631353" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold">Notes (optional)</label>
                                <input type="text" name="notes" class="form-control form-control-sm" placeholder="Confirmed on Wakanow portal">
                            </div>
                            <div class="col-md-3">
                                <button type="submit" class="btn btn-sm btn-success w-100">Mark Ticketed &amp; Email User</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        @endif

        @if($providerPaymentStatus === 'paid' && !$refundLog)
            <div class="card border-danger mb-4">
                <div class="card-header bg-danger bg-opacity-10 py-2 d-flex justify-content-between align-items-center">
                    <h6 class="fw-bold text-danger mb-0">Verified Wakanow Cancellation Refund</h6>
                    <small class="text-muted">Only use after Wakanow confirms refund to merchant wallet</small>
                </div>
                <div class="card-body">
                    <form id="admin-verified-refund-form" data-flight-id="{{ $flight->id }}">
                        <div class="row g-2 align-items-end">
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold">Wakanow Refund Reference</label>
                                <input type="text" name="provider_refund_reference" class="form-control form-control-sm" placeholder="e.g. WKN-REF-12345" required>
                            </div>
                            <div class="col-md-5">
                                <label class="form-label small fw-semibold">Cancellation / Verification Reason</label>
                                <input type="text" name="reason" class="form-control form-control-sm" placeholder="Airline could not ticket; Wakanow refunded merchant wallet" required>
                            </div>
                            <div class="col-md-3">
                                <button type="submit" class="btn btn-sm btn-danger w-100">Process Verified Refund</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        @endif
    @endif

    <!-- Financial / Wallet Transaction Breakdown -->
    <div class="card bg-light border mb-4">
        <div class="card-body p-3">
            <h6 class="fw-bold text-dark mb-3"><i class="uil-wallet me-1"></i> Wallet Transaction Breakdown</h6>
            <div class="row text-center">
                <div class="col-md-3 border-end">
                    <small class="text-muted d-block">Amount Before</small>
                    <strong class="text-dark fs-6">{{ is_numeric($amountBefore) ? '₦'.number_format((float) $amountBefore, 2) : $amountBefore }}</strong>
                </div>
                <div class="col-md-3 border-end">
                    <small class="text-muted d-block">Service Charge</small>
                    <strong class="text-warning fs-6">₦{{ number_format((float) $charges, 2) }}</strong>
                </div>
                <div class="col-md-3 border-end">
                    <small class="text-muted d-block">Total Amount Debited</small>
                    <strong class="text-danger fs-6">₦{{ number_format($totalDebited, 2) }}</strong>
                </div>
                <div class="col-md-3">
                    <small class="text-muted d-block">Amount After</small>
                    <strong class="text-success fs-6">{{ is_numeric($amountAfter) ? '₦'.number_format((float) $amountAfter, 2) : $amountAfter }}</strong>
                </div>
            </div>
        </div>
    </div>

    <!-- Flight Itinerary -->
    <h6 class="fw-bold mb-3"><i class="uil-plane me-1"></i> Flight Itinerary</h6>
    @if(count($flightModels) > 0)
        @foreach($flightModels as $leg)
            <div class="card border mb-3">
                <div class="card-body p-3">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <strong class="text-primary fs-6">{{ $leg['AirlineName'] ?? 'Airline' }} (Flight {{ $leg['Name'] ?? '' }})</strong>
                        <span class="badge bg-soft-info text-info">Duration: {{ $leg['TripDuration'] ?? 'N/A' }}</span>
                    </div>
                    <div class="row text-center align-items-center">
                        <div class="col-md-5 text-start">
                            <span class="fw-bold fs-5">{{ $leg['DepartureCode'] ?? '' }}</span> - {{ $leg['DepartureName'] ?? '' }}<br>
                            <small class="text-muted">{{ isset($leg['DepartureTime']) ? date('d M Y, H:i', strtotime($leg['DepartureTime'])) : 'N/A' }}</small>
                        </div>
                        <div class="col-md-2">
                            <i class="uil-arrow-right fs-2 text-muted"></i>
                        </div>
                        <div class="col-md-5 text-end">
                            <span class="fw-bold fs-5">{{ $leg['ArrivalCode'] ?? '' }}</span> - {{ $leg['ArrivalName'] ?? '' }}<br>
                            <small class="text-muted">{{ isset($leg['ArrivalTime']) ? date('d M Y, H:i', strtotime($leg['ArrivalTime'])) : 'N/A' }}</small>
                        </div>
                    </div>
                </div>
            </div>
        @endforeach
    @else
        <p class="text-muted bg-light p-3 rounded">No flight leg details available.</p>
    @endif

    <!-- Passenger Details -->
    <h6 class="fw-bold mt-4 mb-3"><i class="uil-users-alt me-1"></i> Passenger Details</h6>
    @if(count($travellers) > 0)
        <div class="table-responsive">
            <table class="table table-sm table-bordered">
                <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>Name</th>
                    <th>Gender</th>
                    <th>Type</th>
                    <th>Ticket Number</th>
                    <th>Contact</th>
                </tr>
                </thead>
                <tbody>
                @foreach($travellers as $index => $traveller)
                    <tr>
                        <td>{{ $index + 1 }}</td>
                        <td><strong class="text-dark">{{ $traveller['Title'] ?? '' }} {{ $traveller['FirstName'] ?? '' }} {{ $traveller['LastName'] ?? '' }}</strong></td>
                        <td>{{ $traveller['Gender'] ?? 'N/A' }}</td>
                        <td><span class="badge bg-info">{{ $traveller['PassengerType'] ?? 'Adult' }}</span></td>
                        @php
                            $passengerTicket = !empty($traveller['TicketNumber'])
                                ? $traveller['TicketNumber']
                                : ($ticketNumbers[$index] ?? null);
                        @endphp
                        <td>
                            @if(!empty($passengerTicket))
                                <span class="badge bg-success">{{ $passengerTicket }}</span>
                            @elseif($ticketingStatus === 'issued')
                                <span class="badge bg-success">ISSUED (PORTAL)</span>
                            @else
                                <span class="badge bg-warning text-dark">PENDING</span>
                            @endif
                        </td>
                        <td>
                            <small class="d-block">{{ $traveller['Email'] ?? 'N/A' }}</small>
                            <small class="text-muted">{{ $traveller['PhoneNumber'] ?? ($traveller['phone'] ?? '') }}</small>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @else
        <p class="text-muted bg-light p-3 rounded">No passenger details recorded.</p>
    @endif

</div>

<div class="modal-footer bg-light">
    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
</div>
