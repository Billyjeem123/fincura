<?php

namespace App\Http\Controllers\v1\Admin;

use App\Helpers\FlightLogger;
use App\Http\Controllers\Controller;
use App\Models\AdminActivityLog;
use App\Models\FlightBooking;
use App\Models\FlightTransaction;
use App\Models\TransactionLog;
use App\Services\FlightRefundService;
use App\Services\SweepConstants;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Yajra\DataTables\Facades\DataTables;

class FlightManagementController extends Controller
{
    public function index()
    {
        AdminActivityLog::track('Flight', 'Viewed all flight transactions');

        $stats = [
            'total' => FlightTransaction::count(),
            'manual_ticketing' => FlightBooking::where(function ($q) {
                $q->where('ticketing_status', FlightBooking::TICKETING_MANUAL_REQUIRED)
                    ->orWhere('status', FlightBooking::STATUS_PAID_TICKETING_PENDING);
            })->count(),
            'needs_reconciliation' => FlightBooking::where(function ($q) {
                $q->where('status', FlightBooking::STATUS_NEEDS_RECONCILIATION)
                    ->orWhere('provider_payment_status', FlightBooking::PAYMENT_UNKNOWN_TIMEOUT);
            })->count(),
            'unswept' => TransactionLog::where('type', 'debit')
                ->where(function ($q) {
                    $q->where('category', 'flight_payment')
                        ->orWhere('service_type', 'flight_payment');
                })
                ->whereIn('fee_sweep_status', SweepConstants::OUTSTANDING_SWEEP_STATUSES)
                ->count(),
        ];

        return view('dashboard.flights.index', compact('stats'));
    }

    public function getTransactionsData(Request $request)
    {
        $query = FlightTransaction::query()
            ->leftJoin('users', 'flight_transactions.user_id', '=', 'users.id')
            ->leftJoin('flight_bookings', 'flight_transactions.reference', '=', 'flight_bookings.provider_booking_id')
            ->leftJoin('transaction_logs', function ($join) {
                $join->on('transaction_logs.id', '=', 'flight_bookings.transaction_log_id');
            })
            ->select(
                'flight_transactions.*',
                'users.first_name',
                'users.last_name',
                'users.email',
                'flight_bookings.id as booking_pk',
                'flight_bookings.pnr_number as booking_pnr',
                'flight_bookings.provider_payment_status',
                'flight_bookings.ticketing_status',
                'flight_bookings.ticket_numbers',
                'flight_bookings.refund_transaction_log_id',
                'transaction_logs.id as tx_log_id',
                'transaction_logs.status as tx_log_status',
                'transaction_logs.fee_sweep_status',
                'transaction_logs.fee_sweep_reference',
                'transaction_logs.charges as log_charges'
            );

        $filter = strtolower(trim((string) $request->query('filter', 'all')));
        if ($filter === 'manual_ticketing') {
            $query->where(function ($q) {
                $q->where('flight_bookings.ticketing_status', FlightBooking::TICKETING_MANUAL_REQUIRED)
                    ->orWhere('flight_transactions.status', FlightBooking::STATUS_PAID_TICKETING_PENDING);
            });
        } elseif ($filter === 'needs_reconciliation') {
            $query->where(function ($q) {
                $q->where('flight_bookings.status', FlightBooking::STATUS_NEEDS_RECONCILIATION)
                    ->orWhere('flight_bookings.provider_payment_status', FlightBooking::PAYMENT_UNKNOWN_TIMEOUT)
                    ->orWhere('flight_transactions.status', FlightBooking::STATUS_NEEDS_RECONCILIATION);
            });
        } elseif ($filter === 'unswept') {
            $query->whereIn('transaction_logs.fee_sweep_status', SweepConstants::OUTSTANDING_SWEEP_STATUSES);
        } elseif ($filter === 'confirmed') {
            $query->where('flight_transactions.status', 'confirmed');
        } elseif ($filter === 'refunded') {
            $query->where(function ($q) {
                $q->where('flight_transactions.status', 'refunded')
                    ->orWhereNotNull('flight_bookings.refund_transaction_log_id');
            });
        } elseif ($filter === 'failed') {
            $query->whereIn('flight_transactions.status', ['failed', 'failed_exception', 'cancelled']);
        }

        return DataTables::of($query)
            ->addIndexColumn()
            ->addColumn('customer', function ($row) {
                $name = e(trim("{$row->first_name} {$row->last_name}") ?: 'N/A');
                $email = e($row->email ?: 'N/A');
                return "<div>
                        <strong class='text-dark'>{$name}</strong><br>
                        <small class='text-muted'>{$email}</small>
                    </div>";
            })
            ->addColumn('booking_info', function ($row) {
                $pnr = $row->booking_pnr ?: 'N/A';
                if ($pnr === 'N/A' && !empty($row->flight_details)) {
                    $details = is_string($row->flight_details) ? json_decode($row->flight_details, true) : $row->flight_details;
                    $pnr = $details['pnr_number'] ?? 'N/A';
                }
                $ref = e($row->reference);
                $pnrSafe = e($pnr);
                $txBadge = $row->tx_log_id ? "<small class='text-muted ms-1'>TX #{$row->tx_log_id}</small>" : '';
                return "<div>
                        <span class='fw-semibold text-dark'>Ref: {$ref}</span>{$txBadge}<br>
                        <small class='text-primary fw-bold'>PNR: {$pnrSafe}</small>
                    </div>";
            })
            ->addColumn('amount', function ($row) {
                return '<span class="fw-bold text-dark">₦' . number_format((float) $row->amount, 2) . '</span>';
            })
            ->addColumn('payment_status', function ($row) {
                $providerPay = strtolower((string) ($row->provider_payment_status ?? ''));
                $txStatus = strtolower((string) ($row->tx_log_status ?? ''));
                $label = $providerPay !== '' ? $providerPay : ($txStatus !== '' ? $txStatus : 'unknown');
                $badge = match ($label) {
                    'paid', 'successful', 'success' => 'bg-success',
                    'unknown_timeout', 'needs_reconciliation', 'payment_processing', 'pending' => 'bg-warning text-dark',
                    'refunded', 'refund_processing' => 'bg-secondary',
                    'failed' => 'bg-danger',
                    default => 'bg-light text-dark border',
                };
                return '<span class="badge ' . $badge . '">' . e(strtoupper(str_replace('_', ' ', $label))) . '</span>';
            })
            ->addColumn('ticketing_status', function ($row) {
                $ticketing = strtolower((string) ($row->ticketing_status ?? ''));
                if ($ticketing === '') {
                    $ticketing = strtolower((string) $row->status) === 'confirmed' ? 'issued' : strtolower((string) $row->status);
                }
                $badge = match ($ticketing) {
                    'issued', 'confirmed' => 'bg-success',
                    'manual_ticketing_required', 'paid_ticketing_pending' => 'bg-info text-dark',
                    'cancelled', 'refunded' => 'bg-secondary',
                    'failed' => 'bg-danger',
                    default => 'bg-warning text-dark',
                };
                return '<span class="badge ' . $badge . '">' . e(strtoupper(str_replace('_', ' ', $ticketing))) . '</span>';
            })
            ->addColumn('settlement_status', function ($row) {
                $sweep = strtolower((string) ($row->fee_sweep_status ?? ''));
                if ($sweep === '') {
                    return '<span class="badge bg-light text-dark border">N/A</span>';
                }
                $badge = match ($sweep) {
                    'completed', 'completed_ngn', 'skipped_auto_sweep', 'skipped_no_fee', 'skipped_provider' => 'bg-success',
                    'skipped_refunded' => 'bg-secondary',
                    'pending', 'processing' => 'bg-warning text-dark',
                    'needs_review', 'failed', 'failed_ngn_sweep' => 'bg-danger',
                    default => 'bg-light text-dark border',
                };
                return '<span class="badge ' . $badge . '">' . e(strtoupper(str_replace('_', ' ', $sweep))) . '</span>';
            })
            ->addColumn('status', function ($row) {
                $status = strtolower((string) $row->status);
                $badge = match ($status) {
                    'confirmed', 'success', 'completed' => 'bg-success',
                    'paid_ticketing_pending' => 'bg-info text-dark',
                    'needs_reconciliation' => 'bg-warning text-dark',
                    'refunded', 'refund_processing' => 'bg-secondary',
                    'failed', 'cancelled' => 'bg-danger',
                    default => 'bg-warning text-dark',
                };
                return '<span class="badge ' . $badge . ' px-2 py-1">' . e(strtoupper(str_replace('_', ' ', $status))) . '</span>';
            })
            ->addColumn('date', function ($row) {
                return $row->created_at ? date('d/m/Y H:i', strtotime($row->created_at)) : 'N/A';
            })
            ->addColumn('action', function ($row) {
                return '<button class="btn btn-sm btn-primary view-flight-btn" data-id="' . (int) $row->id . '">
                        <i class="uil-eye me-1"></i> View Details
                    </button>';
            })
            ->rawColumns(['customer', 'booking_info', 'amount', 'payment_status', 'ticketing_status', 'settlement_status', 'status', 'action'])
            ->make(true);
    }

    public function getBookingDetails($id)
    {
        $flight = FlightTransaction::leftJoin('users', 'flight_transactions.user_id', '=', 'users.id')
            ->select(
                'flight_transactions.*',
                'users.first_name',
                'users.last_name',
                'users.email',
                'users.phone'
            )
            ->where('flight_transactions.id', $id)
            ->firstOrFail();

        $booking = FlightBooking::where('provider_booking_id', $flight->reference)->first();

        $txLog = null;
        if ($booking && $booking->transaction_log_id) {
            $txLog = TransactionLog::find($booking->transaction_log_id);
        }
        if (!$txLog) {
            $txLog = TransactionLog::where(function ($q) {
                $q->where('service_type', 'flight_payment')
                    ->orWhere('category', 'flight_payment');
            })
                ->where(function ($q) use ($flight) {
                    if (!empty($flight->idempotency_key)) {
                        $q->where('idempotency_key', $flight->idempotency_key);
                    }
                    $q->orWhere('transaction_reference', $flight->reference);
                })
                ->orderByDesc('id')
                ->first();
        }

        $refundLog = ($booking && $booking->refund_transaction_log_id)
            ? TransactionLog::find($booking->refund_transaction_log_id)
            : null;

        $responseData = $flight->response_data;
        if (is_string($responseData)) {
            $responseData = json_decode($responseData, true);
        }

        $flightDetails = $flight->flight_details;
        if (is_string($flightDetails)) {
            $flightDetails = json_decode($flightDetails, true);
        }

        $logPayload = [];
        if ($txLog && !empty($txLog->payload)) {
            $rawPayload = is_string($txLog->payload) ? json_decode($txLog->payload, true) : $txLog->payload;
            $logPayload = TransactionLog::stripSensitiveData($rawPayload ?? []);
        }

        return view('dashboard.flights.partials.details_modal_content', compact(
            'flight',
            'booking',
            'txLog',
            'refundLog',
            'responseData',
            'flightDetails',
            'logPayload'
        ))->render();
    }

    /**
     * Admin action: record manually issued Wakanow ticket numbers for a paid booking
     * and notify the customer exactly once.
     */
    public function markManuallyTicketed(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'ticket_numbers' => 'required|string|max:500',
            'notes'          => 'nullable|string|max:500',
        ]);

        $ticketNumbers = array_values(array_filter(array_map(
            fn ($t) => trim($t),
            preg_split('/[\r\n,;]+/', $validated['ticket_numbers'])
        )));

        if (empty($ticketNumbers)) {
            return response()->json([
                'success' => false,
                'message' => 'Please enter at least one valid e-ticket number.',
            ], 422);
        }

        $flight = FlightTransaction::findOrFail($id);
        $booking = FlightBooking::where('provider_booking_id', $flight->reference)->first();

        if (!$booking) {
            return response()->json([
                'success' => false,
                'message' => 'No linked flight booking record found for this transaction.',
            ], 404);
        }

        if ($booking->provider_payment_status !== FlightBooking::PAYMENT_PAID) {
            return response()->json([
                'success' => false,
                'message' => "Cannot mark booking as ticketed while provider payment status is '{$booking->provider_payment_status}'.",
            ], 409);
        }

        $adminId = Auth::guard('admin')->id() ?? Auth::id();
        $notes = trim((string) ($validated['notes'] ?? ''));

        DB::transaction(function () use ($booking, $flight, $ticketNumbers, $notes, $adminId): void {
            /** @var FlightBooking $locked */
            $locked = FlightBooking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            $locked->update([
                'status'                      => FlightBooking::STATUS_CONFIRMED,
                'ticketing_status'            => FlightBooking::TICKETING_ISSUED,
                'ticket_numbers'              => $ticketNumbers,
                'ticketed_at'                 => now(),
                'provider_verification_notes' => trim("Manually ticketed by Admin #{$adminId}. " . $notes),
            ]);

            $flight->update(['status' => FlightBooking::STATUS_CONFIRMED]);
        });

        // Send customer e-ticket confirmation once (deduplicated by invoice_sent_at)
        $claimedEmail = FlightBooking::whereKey($booking->id)
            ->whereNull('invoice_sent_at')
            ->update(['invoice_sent_at' => now()]);

        if ($claimedEmail > 0) {
            try {
                $freshBooking = $booking->fresh('user');
                $customerEmail = $freshBooking->lead_passenger_email ?: $freshBooking->user?->email;
                if (!empty($customerEmail)) {
                    Mail::raw(
                        "Your flight ticket for Booking {$freshBooking->provider_booking_id} (PNR: {$freshBooking->pnr_number}) has now been issued.\n\n"
                        . "Ticket Number(s): " . implode(', ', $ticketNumbers) . "\n\n"
                        . "Thank you for booking with us.",
                        fn ($m) => $m->to($customerEmail)->subject("Flight E-Ticket Issued - {$freshBooking->provider_booking_id}")
                    );
                }
            } catch (\Throwable $e) {
                FlightLogger::error('[ADMIN-FLIGHT-TICKET] Failed sending ticket issued email.', [
                    'booking_id' => $booking->provider_booking_id,
                    'error'      => $e->getMessage(),
                ]);
            }
        }

        AdminActivityLog::track('Flight', "Marked booking {$booking->provider_booking_id} as manually ticketed (" . count($ticketNumbers) . " ticket(s))");

        return response()->json([
            'success' => true,
            'message' => 'Booking marked as ticketed and customer notified.',
        ]);
    }

    /**
     * Admin action: process a verified post-payment cancellation refund via FlightRefundService.
     */
    public function processVerifiedRefund(Request $request, int $id, FlightRefundService $refundService): JsonResponse
    {
        $validated = $request->validate([
            'provider_refund_reference' => 'required|string|max:120',
            'reason'                    => 'required|string|max:500',
        ]);

        $flight = FlightTransaction::findOrFail($id);
        $booking = FlightBooking::where('provider_booking_id', $flight->reference)->first();

        if (!$booking) {
            return response()->json([
                'success' => false,
                'message' => 'No linked flight booking record found for this transaction.',
            ], 404);
        }

        $adminId = Auth::guard('admin')->id() ?? Auth::id();
        $result = $refundService->processVerifiedCancellationRefund(
            $booking,
            trim($validated['provider_refund_reference']),
            trim($validated['reason']),
            $adminId ? (int) $adminId : null
        );

        if (!($result['success'] ?? false)) {
            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'Unable to process verified flight refund.',
            ], 409);
        }

        AdminActivityLog::track(
            'Flight',
            "Processed verified refund for booking {$booking->provider_booking_id} (Ref: {$validated['provider_refund_reference']}, Mode: " . ($result['accounting_mode'] ?? 'n/a') . ")"
        );

        return response()->json([
            'success' => true,
            'message' => !empty($result['duplicate'])
                ? 'This booking was already refunded (no duplicate credit issued).'
                : 'Verified flight refund completed (' . ($result['accounting_mode'] ?? 'processed') . ').',
            'data'    => $result,
        ]);
    }
}
