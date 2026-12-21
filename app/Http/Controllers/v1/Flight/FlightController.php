<?php

namespace App\Http\Controllers\v1\Flight;

use App\Events\PushNotificationEvent;
use App\Helpers\FlightLogger;
use App\Helpers\FlightLogSanitizer;
use App\Http\Controllers\Controller;
use App\Http\Requests\BookFlightRequest;
use App\Mail\FlightBookingInvoice;
use App\Models\Airport;
use App\Models\FlightBooking;
use App\Models\FlightIdempotencyRecord;
use App\Models\FlightTransaction;
use App\Models\PaymentServiceCharges;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\User;
use App\Services\FlightRefundService;
use App\Services\FlightService;
use App\Services\SafeHavenSettlementService;
use App\Helpers\Utility;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class FlightController extends Controller
{
    protected FlightService $flightService;

    public function __construct(FlightService $flightService)
    {
        $this->flightService = $flightService;
    }

    /**
     * Get airport list with search and limit
     */
    public function airports(): JsonResponse
    {
        try {
            $search = request()->query('search');

            $query = Airport::query();

            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('country', 'LIKE', "%{$search}%")
                        ->orWhere('city', 'LIKE', "%{$search}%")
                        ->orWhere('city_country', 'LIKE', "%{$search}%");
                });
            }

            $airports = $query->limit(100)->get();

            if ($airports->isEmpty()) {
                return $this->handleApiResponse([
                    'success' => false,
                    'message' => 'No airport found',
                    'data' => [],
                    'status_code' => 404
                ], 'Airport not found');
            }

            return $this->handleApiResponse([
                'success' => true,
                'message' => 'Airport retrieved',
                'data' => $airports,
                'status_code' => 200
            ], 'Airport retrieved');

        } catch (\Exception $e) {
            return Utility::outputData(false, 'Unable to fetch airport list', [], 500);
        }
    }


    /**
     * Flight Search
     */
    public function searchFlights(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'adults' => 'integer|min:1|max:6',
                'children' => 'integer|min:0|max:4',
                'infants' => 'integer|min:0|max:4',
                'cabinClass' => 'in:F,C,W,Y',
                'currency' => 'in:NGN,GHS',
                'itineraries' => 'required|array|min:1',
                'itineraries.*.departure' => 'required|string|size:3',
                'itineraries.*.destination' => 'required|string|size:3',
                'itineraries.*.departureDate' => 'required|date|after_or_equal:today',
            ]);

            $params = array_merge([
                'adults' => 1,
                'children' => 0,
                'infants' => 0,
                'cabinClass' => 'Y',
                'currency' => 'NGN',
            ], $validated);

            $searchType = match (count($params['itineraries'])) {
                1 => "OneWay",
                2 => "Return",
                default => "Multidestination",
            };

            $itineraries = [];
            foreach ($params['itineraries'] as $itinerary) {
                $itineraries[] = [
                    "Departure" => strtoupper($itinerary['departure']),
                    "Destination" => strtoupper($itinerary['destination']),
                    "DepartureDate" => Carbon::parse($itinerary['departureDate'])->format("m/d/Y"),
                    "Ticketclass" => $params['cabinClass'],
                ];
            }

            $payload = [
                "FlightSearchType" => $searchType,
                "Ticketclass" => $params['cabinClass'],
                "Adults" => (int)$params['adults'],
                "Children" => (int)$params['children'],
                "Infants" => (int)$params['infants'],
                "TargetCurrency" => $params['currency'],
                "Itineraries" => $itineraries
            ];

            $response = $this->flightService->searchFlights($payload);

            $response['search_type'] = $searchType;
            $response['flight_count'] = (isset($response['data'])
                && is_array($response['data'])
                && array_is_list($response['data']))
                ? count($response['data'])
                : 0;

            return $this->handleApiResponse($response, 'Flight search completed');

        } catch (ValidationException $e) {
            return $this->handleApiResponse([
                'success' => false,
                'message' => 'Validation failed',
                'data'    => $e->errors(),
                'status_code' => 422,
            ], 'Validation failed');

        } catch (\Exception $e) {
            FlightLogger::error("Flight search error", [
                'error' => $e->getMessage(),
                'input' => $request->all()
            ]);

            return $this->handleApiResponse([
                'success' => false,
                'message' => 'Unable to search flights',
                'data'    => ['error' => $e->getMessage()],
                'status_code' => 500,
            ], 'Unable to search flights');
        }
    }


    /**
     * Select a flight for pricing details
     */
    public function selectFlight(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'selectData' => 'required|string',
                'currency' => 'sometimes|in:NGN,GHS',
            ]);

            $payload = [
                'selectData' => $validated['selectData'],
                'TargetCurrency' => $validated['currency'] ?? 'NGN'
            ];
            $response = $this->flightService->selectFlight($payload);

            if (is_array($response) && !isset($response['success'])) {
                $response = ['success' => true, 'data' => $response];
            }

            return $this->handleApiResponse($response, 'Flight selection completed');

        } catch (ValidationException $e) {
            return Utility::outputData(false, 'Validation failed', $e->errors(), 422);

        } catch (\Exception $e) {
            FlightLogger::error("Flight selection error", [
                'error' => $e->getMessage(),
                'input' => $request->all()
            ]);
            return Utility::outputData(false, 'Unable to select flight', [], 500);
        }
    }

    public function bookFlight(BookFlightRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();
            $response = $this->flightService->bookFlight($validated);

            # Persist booking for later ticketing + user history (only on provider success)
            if (($response['success'] ?? false) && isset($response['data']) && is_array($response['data'])) {
                try {
                    $booking = $this->storeFlightBooking(
                        $request->user()->id,
                        $validated,
                        $response['data']
                    );

                    $response['booking'] = $booking;
                } catch (\Throwable $bookingError) {
                    FlightLogger::error("Flight booking persistence failed", [
                        'error' => $bookingError->getMessage(),
                        'booking_id' => $validated['BookingId'] ?? null,
                    ]);
                }
            }

            return $this->handleApiResponse($response, 'Flight booking completed');

        } catch (\Throwable $e) {
            FlightLogger::error("Flight booking error", [
                'error' => $e->getMessage(),
                'booking_id' => $request->input('booking_id')
            ]);
            return Utility::outputData(false, 'Unable to book flight', [], 500);
        }
    }

    public function ticketFlight(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'BookingId' => 'required|string|max:100',
            'PnrNumber' => 'required|string|max:50',
            'Amount'    => 'required|numeric|min:1',
            'Currency'  => 'sometimes|string|in:NGN,GHS',
        ]);

        $user = $request->user();
        $userId = (int) $user->id;
        $bookingId = trim((string) $validated['BookingId']);
        $pnrNumber = trim((string) $validated['PnrNumber']);
        $amount = bcadd((string) $validated['Amount'], '0', 2);
        $currency = strtoupper(trim((string) ($validated['Currency'] ?? 'NGN')));

        $charges = bcadd((string) PaymentServiceCharges::get('flight', 0), '0', 2);
        $totalAmount = bcadd($amount, $charges, 2);

        $idempotencyKey = trim((string) (
            $request->attributes->get('idempotency_key')
            ?? $request->header('Idempotency-Key')
            ?? $request->input('idempotency_key')
            ?? ''
        ));
        $idempotencyKey = $idempotencyKey !== '' ? $idempotencyKey : null;

        $fingerprint = $this->flightService->computePaymentFingerprint(
            $userId,
            $bookingId,
            $pnrNumber,
            $amount,
            $currency
        );

        // =========================================================================
        // PHASE A: Atomic DB Claim, Ownership Check, Idempotency & Wallet Debit
        // Commits BEFORE calling Wakanow so no DB locks are held over external HTTP
        // and a post-provider crash never rolls back a real Wakanow payment.
        // =========================================================================
        $claimOutcome = Utility::executeWithWalletLock(function () use (
            $user,
            $userId,
            $bookingId,
            $pnrNumber,
            $amount,
            $charges,
            $totalAmount,
            $currency,
            $idempotencyKey,
            $fingerprint
        ): array {
            return DB::transaction(function () use (
                $user,
                $userId,
                $bookingId,
                $pnrNumber,
                $amount,
                $charges,
                $totalAmount,
                $currency,
                $idempotencyKey,
                $fingerprint
            ): array {
                // 1. Persistent DB-backed idempotency & parameter-mismatch check
                if ($idempotencyKey !== null) {
                    $existingIdem = FlightIdempotencyRecord::where('idempotency_key', $idempotencyKey)
                        ->lockForUpdate()
                        ->first();

                    if ($existingIdem) {
                        if ($existingIdem->request_fingerprint !== $fingerprint) {
                            return [
                                'action'      => 'reject',
                                'http_status' => 409,
                                'body'        => [
                                    'success' => false,
                                    'message' => 'Idempotency key has already been used with different payment parameters.',
                                ],
                            ];
                        }

                        if ($existingIdem->status === FlightIdempotencyRecord::STATUS_COMPLETED) {
                            return [
                                'action'      => 'replay',
                                'http_status' => $existingIdem->http_status ?? 200,
                                'body'        => $existingIdem->response_payload ?? [
                                    'success' => true,
                                    'message' => 'Flight payment already processed.',
                                ],
                            ];
                        }

                        if ($existingIdem->status === FlightIdempotencyRecord::STATUS_FAILED) {
                            return [
                                'action'      => 'replay',
                                'http_status' => $existingIdem->http_status ?? 400,
                                'body'        => $existingIdem->response_payload ?? [
                                    'success' => false,
                                    'message' => 'Previous payment attempt failed.',
                                ],
                            ];
                        }

                        if ($existingIdem->status === FlightIdempotencyRecord::STATUS_NEEDS_RECONCILIATION) {
                            return [
                                'action'      => 'replay',
                                'http_status' => 202,
                                'body'        => $existingIdem->response_payload ?? [
                                    'success' => false,
                                    'status'  => FlightBooking::STATUS_NEEDS_RECONCILIATION,
                                    'message' => 'Your flight payment is being verified. Do not retry payment.',
                                ],
                            ];
                        }

                        return [
                            'action'      => 'reject',
                            'http_status' => 409,
                            'body'        => [
                                'success' => false,
                                'message' => 'A payment request with this idempotency key is already in progress.',
                            ],
                        ];
                    }
                }

                // 2. DB-backed payment execution claim on FlightBooking (blocks concurrent requests
                //    even when they carry DIFFERENT idempotency keys)
                $booking = FlightBooking::where('provider_booking_id', $bookingId)
                    ->lockForUpdate()
                    ->first();

                if ($booking) {
                    if ((int) $booking->user_id !== $userId) {
                        return [
                            'action'      => 'reject',
                            'http_status' => 403,
                            'body'        => [
                                'success' => false,
                                'message' => 'You do not have permission to pay for this booking.',
                            ],
                        ];
                    }

                    if (in_array($booking->provider_payment_status, [
                        FlightBooking::PAYMENT_PROCESSING,
                        FlightBooking::PAYMENT_PAID,
                        FlightBooking::PAYMENT_UNKNOWN_TIMEOUT,
                    ], true)) {
                        return [
                            'action'      => 'reject',
                            'http_status' => 409,
                            'body'        => [
                                'success'                 => false,
                                'message'                 => 'This booking already has a payment in progress, completed, or awaiting verification.',
                                'provider_payment_status' => $booking->provider_payment_status,
                                'ticketing_status'        => $booking->ticketing_status,
                            ],
                        ];
                    }
                } else {
                    $booking = FlightBooking::create([
                        'user_id'                 => $userId,
                        'provider_booking_id'     => $bookingId,
                        'pnr_number'              => $pnrNumber,
                        'status'                  => FlightBooking::STATUS_PENDING,
                        'provider_payment_status' => FlightBooking::PAYMENT_UNPAID,
                        'ticketing_status'        => FlightBooking::TICKETING_NOT_STARTED,
                        'currency'                => $currency,
                    ]);
                }

                // 3. Pre-debit SafeHaven liquidity check (when preferred_provider === 'safehaven' && !should_sweep)
                $preferredProvider = strtolower(trim((string) Settings::get('preferred_provider', '')));
                $shouldAutoSweep = filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);
                if ($preferredProvider === 'safehaven' && !$shouldAutoSweep) {
                    $userVa = $user->provider_virtual_accounts()
                        ->where('provider', 'safehaven')
                        ->whereNotNull('account_number')
                        ->first();

                    if (!$userVa) {
                        return [
                            'action'      => 'reject',
                            'http_status' => 400,
                            'body'        => [
                                'success' => false,
                                'status'  => false,
                                'message' => 'No SafeHaven virtual account linked to your profile.',
                            ],
                        ];
                    }

                    $liquidity = app(SafeHavenSettlementService::class)->verifyVirtualAccountLiquidity(
                        $userVa,
                        $totalAmount,
                        'flight',
                        $user
                    );

                    if (!($liquidity['sufficient'] ?? false)) {
                        return [
                            'action'      => 'reject',
                            'http_status' => 400,
                            'body'        => [
                                'success' => false,
                                'status'  => false,
                                'message' => $liquidity['user_message'] ?? 'Insufficient balance to complete flight payment.',
                            ],
                        ];
                    }
                }

                // 4. Atomic wallet debit (row-locked inside wallet lock + DB transaction)
                $wallet = \App\Models\Wallet::where('user_id', $userId)->lockForUpdate()->first();
                if (!$wallet) {
                    return [
                        'action'      => 'reject',
                        'http_status' => 400,
                        'body'        => [
                            'success' => false,
                            'message' => 'Wallet not found for user',
                        ],
                    ];
                }

                $beforeStr = bcadd((string) $wallet->amount, '0', 2);
                if (bccomp($beforeStr, $totalAmount, 2) < 0) {
                    return [
                        'action'      => 'reject',
                        'http_status' => 400,
                        'body'        => [
                            'success' => false,
                            'message' => 'Insufficient wallet balance',
                            'data'    => [
                                'current_balance' => $beforeStr,
                                'required'        => $totalAmount,
                            ],
                        ],
                    ];
                }

                $afterStr = bcsub($beforeStr, $totalAmount, 2);
                $wallet->amount = $afterStr;
                $wallet->save();

                $txResult = TransactionLog::create_transaction([
                    'user_id'               => $userId,
                    'service_type'          => 'flight_payment',
                    'category'              => 'flight_payment',
                    'transaction_reference' => $bookingId,
                    'amount'                => $amount,
                    'charges'               => $charges,
                    'amount_before'         => $beforeStr,
                    'amount_after'          => $afterStr,
                    'status'                => 'pending',
                    'fee_sweep_status'      => 'pending',
                    'wallet_id'             => $wallet->id,
                    'provider'              => 'wallet',
                    'currency'              => $currency,
                    'type'                  => 'debit',
                    'description'           => "Flight ticket payment for Booking Number {$bookingId}",
                    'idempotency_key'       => $idempotencyKey,
                ]);

                /** @var TransactionLog $debitTx */
                $debitTx = $txResult['transaction'];

                $flightTx = $this->storeFlightTransaction(
                    $userId,
                    $bookingId,
                    (float) $totalAmount,
                    'pending',
                    ['pnr_number' => $pnrNumber],
                    $idempotencyKey
                );

                $booking->update([
                    'pnr_number'                  => $pnrNumber,
                    'provider_payment_status'     => FlightBooking::PAYMENT_PROCESSING,
                    'transaction_log_id'          => $debitTx->id,
                    'payment_idempotency_key'     => $idempotencyKey,
                    'payment_request_fingerprint' => $fingerprint,
                    'payment_claimed_at'          => now(),
                    'amount'                      => $amount,
                    'charges'                     => $charges,
                    'total_amount'                => $totalAmount,
                    'currency'                    => $currency,
                ]);

                $idemRecord = null;
                if ($idempotencyKey !== null) {
                    $idemRecord = FlightIdempotencyRecord::create([
                        'idempotency_key'     => $idempotencyKey,
                        'user_id'             => $userId,
                        'provider_booking_id' => $bookingId,
                        'request_fingerprint' => $fingerprint,
                        'status'              => FlightIdempotencyRecord::STATUS_PROCESSING,
                        'transaction_log_id'  => $debitTx->id,
                    ]);
                }

                FlightLogger::log('[FLIGHT-CLAIM] Wallet debited and payment claim committed.', [
                    'user_id'        => $userId,
                    'booking_id'     => $bookingId,
                    'transaction_id' => $debitTx->id,
                    'total_amount'   => $totalAmount,
                    'new_balance'    => $afterStr,
                ]);

                return [
                    'action'             => 'claimed',
                    'booking'            => $booking,
                    'debit_transaction'  => $debitTx,
                    'flight_transaction' => $flightTx,
                    'idem_record'        => $idemRecord,
                ];
            });
        }, 'flight_debit', $idempotencyKey ?? $bookingId);

        if (($claimOutcome['action'] ?? '') !== 'claimed') {
            return response()->json(
                $claimOutcome['body'] ?? ['success' => false, 'message' => 'Unable to process flight payment.'],
                $claimOutcome['http_status'] ?? 409
            );
        }

        /** @var FlightBooking $booking */
        $booking = $claimOutcome['booking'];
        /** @var TransactionLog $debitTx */
        $debitTx = $claimOutcome['debit_transaction'];
        /** @var FlightTransaction $flightTx */
        $flightTx = $claimOutcome['flight_transaction'];
        /** @var FlightIdempotencyRecord|null $idemRecord */
        $idemRecord = $claimOutcome['idem_record'];

        // =========================================================================
        // PHASE B: Call Wakanow /api/flight/ticketpnr (outside DB transaction)
        // =========================================================================
        try {
            $response = $this->flightService->ticketFlight($bookingId, $pnrNumber);
        } catch (\Throwable $e) {
            FlightLogger::error('[FLIGHT-PROVIDER-EXCEPTION] Unexpected exception during Wakanow ticketing.', [
                'booking_id'     => $bookingId,
                'transaction_id' => $debitTx->id,
                'error'          => $e->getMessage(),
            ]);
            $response = [
                'success'     => false,
                'ambiguous'   => true,
                'status_code' => 500,
                'message'     => 'Provider communication interrupted.',
                'data'        => [],
            ];
        }

        $sanitizedSummary = FlightLogSanitizer::summarizeProviderResponse($response, $bookingId);
        FlightLogger::log('[FLIGHT-TICKET-OUTCOME] Sanitized Wakanow ticketing summary.', array_merge($sanitizedSummary, [
            'transaction_id' => $debitTx->id,
        ]));

        // =========================================================================
        // PHASE C: Evaluate Provider Outcome & Atomically Finalize Financial State
        // =========================================================================
        $data = is_array($response['data'] ?? null) ? $response['data'] : [];
        $statusDetails = is_array($data['BookingStatusDetails'] ?? null) ? $data['BookingStatusDetails'] : [];
        $flightSummary = is_array($data['FlightBookingSummary'] ?? null) ? $data['FlightBookingSummary'] : [];
        $paymentDetails = is_array($data['BookingPaymentDetails'] ?? null) ? $data['BookingPaymentDetails'] : [];

        $paymentStatus = (string) ($statusDetails['PaymentStatus'] ?? ($paymentDetails['PaymentStatus'] ?? ''));
        $ticketingStatusRaw = (string) ($statusDetails['TicketingStatus'] ?? '');
        $ticketStatusRaw = (string) ($flightSummary['TicketStatus'] ?? '');
        $returnedBookingId = isset($data['BookingId']) ? trim((string) $data['BookingId']) : '';
        $returnedCurrency = strtoupper(trim((string) ($paymentDetails['TotalPrice']['CurrencyCode'] ?? $currency)));
        $isAmbiguousResponse = !empty($response['ambiguous']) || isset($data['parse_error']);

        // Validate response integrity against expected booking & currency
        $bookingMatches = ($returnedBookingId === '' || $returnedBookingId === $bookingId);
        $currencyMatches = ($returnedCurrency === '' || $returnedCurrency === $currency);

        if (!$isAmbiguousResponse && strcasecmp($paymentStatus, 'Success') === 0 && $bookingMatches && $currencyMatches) {
            // Inspect passenger ticket numbers strictly: ALL passengers must have non-empty TicketNumber
            $travellers = is_array($flightSummary['TravellerDetails'] ?? null) ? $flightSummary['TravellerDetails'] : [];
            $ticketNumbers = [];
            foreach ($travellers as $traveller) {
                if (is_array($traveller)) {
                    $tn = trim((string) ($traveller['TicketNumber'] ?? ''));
                    if ($tn !== '') {
                        $ticketNumbers[] = $tn;
                    }
                }
            }

            $allPassengersTicketed = count($travellers) > 0 && count($ticketNumbers) === count($travellers);
            $isFullyTicketed = strcasecmp($ticketingStatusRaw, 'Success') === 0
                && strcasecmp($ticketStatusRaw, 'Success') === 0
                && $allPassengersTicketed;

            $bookingStatus = $isFullyTicketed
                ? FlightBooking::STATUS_CONFIRMED
                : FlightBooking::STATUS_PAID_TICKETING_PENDING;
            $ticketingState = $isFullyTicketed
                ? FlightBooking::TICKETING_ISSUED
                : FlightBooking::TICKETING_MANUAL_REQUIRED;

            $responsePayload = array_merge($response, [
                'success'                 => true,
                'booking_status'          => $bookingStatus,
                'provider_payment_status' => FlightBooking::PAYMENT_PAID,
                'ticketing_status'        => $ticketingState,
                'ticket_numbers'          => $ticketNumbers,
                'transaction_id'          => $debitTx->id,
                'message'                 => $isFullyTicketed
                    ? ($response['message'] ?? 'Flight ticket issued successfully.')
                    : 'Payment received. Your ticket is being issued manually and will be sent shortly.',
            ]);

            DB::transaction(function () use (
                $debitTx,
                $flightTx,
                $booking,
                $idemRecord,
                $data,
                $amount,
                $charges,
                $bookingStatus,
                $ticketingState,
                $ticketNumbers,
                $isFullyTicketed,
                $responsePayload
            ): void {
                // 1. Atomically transition TransactionLog to 'successful' while retaining
                //    fee_sweep_status = 'pending' as the durable outbox obligation.
                TransactionLog::whereKey($debitTx->id)
                    ->lockForUpdate()
                    ->update([
                        'status' => 'successful',
                    ]);

                // 2. Update FlightTransaction
                FlightTransaction::whereKey($flightTx->id)->update([
                    'status'        => $bookingStatus,
                    'response_data' => $responsePayload,
                ]);

                // 3. Update FlightBooking with independent payment + ticketing state
                $details = $this->extractTripDetails([], $data);
                $bookingUpdate = [
                    'status'                  => $bookingStatus,
                    'provider_payment_status' => FlightBooking::PAYMENT_PAID,
                    'ticketing_status'        => $ticketingState,
                    'ticket_numbers'          => $ticketNumbers,
                    'provider_paid_at'        => now(),
                    'ticketed_at'             => $isFullyTicketed ? now() : null,
                    'ticket_data'             => $data,
                    'amount'                  => $amount,
                    'charges'                 => $charges,
                    'total_amount'            => bcadd($amount, $charges, 2),
                ];

                foreach (['pnr_number', 'airline_name', 'departure_code', 'arrival_code', 'departure_name', 'arrival_name', 'departure_date', 'return_date', 'currency'] as $field) {
                    if (!empty($details[$field])) {
                        $bookingUpdate[$field] = $details[$field];
                    }
                }
                if (!empty($details['flight_details'])) {
                    $bookingUpdate['flight_details'] = $details['flight_details'];
                }

                FlightBooking::whereKey($booking->id)->lockForUpdate()->update($bookingUpdate);

                // 4. Finalize persistent idempotency record
                if ($idemRecord) {
                    FlightIdempotencyRecord::whereKey($idemRecord->id)->update([
                        'status'           => FlightIdempotencyRecord::STATUS_COMPLETED,
                        'http_status'      => 200,
                        'response_payload' => $responsePayload,
                    ]);
                }
            });

            // AFTER DB COMMIT: Dispatch SafeHaven revenue sweep (durable outbox guarantees
            // recovery via sweeps:reconcile-revenue if process crashes right here).
            $freshDebitTx = $debitTx->fresh();
            if ($freshDebitTx) {
                $this->flightService->safelyDispatchFlightRevenueSweep($totalAmount, $freshDebitTx, $user);
            }

            // Notifications (strictly deduplicated via atomic timestamp columns)
            if ($isFullyTicketed) {
                $claimedInvoice = FlightBooking::whereKey($booking->id)
                    ->whereNull('invoice_sent_at')
                    ->update(['invoice_sent_at' => now()]);

                if ($claimedInvoice > 0) {
                    $this->sendBookingInvoice($userId, $data, (float) $amount, (float) $charges);
                    try {
                        event(new PushNotificationEvent(
                            $user,
                            'Flight Ticket Issued',
                            "Your flight ticket for Booking {$bookingId} (PNR: {$pnrNumber}) has been issued.",
                            ['category' => 'transaction']
                        ));
                    } catch (\Throwable) {
                    }
                }
            } else {
                $claimedManualNotice = FlightBooking::whereKey($booking->id)
                    ->whereNull('manual_ticketing_notified_at')
                    ->update(['manual_ticketing_notified_at' => now()]);

                if ($claimedManualNotice > 0) {
                    $this->notifyManualTicketingRequired($user, $booking->fresh(), $debitTx->id, $totalAmount);
                    try {
                        event(new PushNotificationEvent(
                            $user,
                            'Flight Payment Received',
                            "Payment of ₦" . number_format((float) $totalAmount, 2) . " received for Booking {$bookingId}. Your ticket is being issued.",
                            ['category' => 'transaction']
                        ));
                    } catch (\Throwable) {
                    }
                }
            }

            return response()->json($responsePayload, 200);
        }

        // Case 2: Confirmed Provider Payment Failure (explicit non-success payment status, non-ambiguous)
        $confirmedPaymentFailureStatuses = ['failed', 'declined', 'cancelled', 'canceled', 'rejected', 'unpaid'];
        $isConfirmedFailure = !$isAmbiguousResponse
            && $bookingMatches
            && $paymentStatus !== ''
            && in_array(strtolower($paymentStatus), $confirmedPaymentFailureStatuses, true);

        if ($isConfirmedFailure) {
            $refundResult = app(FlightRefundService::class)->refundConfirmedPaymentFailure(
                $booking,
                $debitTx,
                "Wakanow confirmed PaymentStatus='{$paymentStatus}'"
            );

            $failurePayload = [
                'success'                 => false,
                'booking_status'          => FlightBooking::STATUS_FAILED,
                'provider_payment_status' => FlightBooking::PAYMENT_FAILED,
                'ticketing_status'        => FlightBooking::TICKETING_FAILED,
                'message'                 => 'Ticketing failed. Payment was not completed and your wallet has been refunded.',
                'refund_status'           => $refundResult['status'] ?? 'unknown',
            ];

            if ($idemRecord) {
                FlightIdempotencyRecord::whereKey($idemRecord->id)->update([
                    'status'           => FlightIdempotencyRecord::STATUS_FAILED,
                    'http_status'      => 400,
                    'response_payload' => $failurePayload,
                ]);
            }

            return response()->json($failurePayload, 400);
        }

        // Case 3: Ambiguous Provider Outcome (timeout, 5xx, network exception, malformed response,
        // missing PaymentStatus, or booking/currency mismatch) -> NEVER AUTO-REFUND!
        $ambiguousReason = $isAmbiguousResponse
            ? 'Provider timeout/network error or malformed response'
            : (!$bookingMatches || !$currencyMatches
                ? 'Provider response booking/currency mismatch'
                : "Unexpected or missing PaymentStatus ('{$paymentStatus}')");

        $ambiguousPayload = [
            'success'                 => false,
            'booking_status'          => FlightBooking::STATUS_NEEDS_RECONCILIATION,
            'provider_payment_status' => FlightBooking::PAYMENT_UNKNOWN_TIMEOUT,
            'ticketing_status'        => FlightBooking::TICKETING_NOT_STARTED,
            'transaction_id'          => $debitTx->id,
            'message'                 => 'Your flight payment is being verified with the airline partner. Please do not retry payment; we will update your booking shortly.',
        ];

        DB::transaction(function () use ($debitTx, $flightTx, $booking, $idemRecord, $ambiguousReason, $ambiguousPayload): void {
            TransactionLog::whereKey($debitTx->id)->lockForUpdate()->update([
                'status'           => 'needs_reconciliation',
                'fee_sweep_status' => 'needs_review',
                'fee_sweep_error'  => "Ambiguous Wakanow ticketing outcome: {$ambiguousReason}",
            ]);

            FlightBooking::whereKey($booking->id)->lockForUpdate()->update([
                'status'                      => FlightBooking::STATUS_NEEDS_RECONCILIATION,
                'provider_payment_status'     => FlightBooking::PAYMENT_UNKNOWN_TIMEOUT,
                'provider_verification_notes' => $ambiguousReason,
            ]);

            FlightTransaction::whereKey($flightTx->id)->update([
                'status' => FlightBooking::STATUS_NEEDS_RECONCILIATION,
            ]);

            if ($idemRecord) {
                FlightIdempotencyRecord::whereKey($idemRecord->id)->update([
                    'status'           => FlightIdempotencyRecord::STATUS_NEEDS_RECONCILIATION,
                    'http_status'      => 202,
                    'response_payload' => $ambiguousPayload,
                ]);
            }
        });

        FlightLogger::warning('[FLIGHT-RECONCILIATION-REQUIRED] Preserved customer debit; awaiting provider verification.', [
            'booking_id'     => $bookingId,
            'transaction_id' => $debitTx->id,
            'reason'         => $ambiguousReason,
        ]);

        $this->alertAdminAmbiguousFlightPayment($booking->fresh(), $debitTx->id, $totalAmount, $ambiguousReason);

        return response()->json($ambiguousPayload, 202);
    }

    /**
     * Notify customer (payment received, ticket pending) and operations admin when
     * Wakanow returns ManualTicketingRequired or incomplete ticket numbers.
     */
    private function notifyManualTicketingRequired(User $user, FlightBooking $booking, int $transactionId, string $totalAmount): void
    {
        try {
            $customerEmail = $booking->lead_passenger_email ?: $user->email;
            if (!empty($customerEmail)) {
                Mail::raw(
                    "Your payment of NGN {$totalAmount} for flight booking {$booking->provider_booking_id} (PNR: {$booking->pnr_number}) has been received.\n\n"
                    . "Your e-ticket is currently being issued manually by our airline partner and will be emailed to you as soon as ticketing is completed. "
                    . "You do not need to pay again.",
                    fn ($m) => $m->to($customerEmail)->subject("Flight Payment Received - Ticket Processing ({$booking->provider_booking_id})")
                );
            }
        } catch (\Throwable $e) {
            FlightLogger::error('[FLIGHT-NOTIFY] Failed sending manual-ticketing notice to customer.', [
                'booking_id' => $booking->provider_booking_id,
                'error'      => $e->getMessage(),
            ]);
        }

        try {
            $adminEmail = Settings::get('admin_alert_email');
            if (!empty($adminEmail)) {
                Mail::raw(
                    "[ACTION REQUIRED] Paid flight booking requires manual ticketing follow-up with Wakanow.\n\n"
                    . "Booking ID: {$booking->provider_booking_id}\n"
                    . "PNR: {$booking->pnr_number}\n"
                    . "Transaction ID: #{$transactionId}\n"
                    . "User ID: {$user->id}\n"
                    . "Total Paid: NGN {$totalAmount}\n"
                    . "Ticketing Status: {$booking->ticketing_status}",
                    fn ($m) => $m->to($adminEmail)->subject("[MANUAL TICKETING REQUIRED] Flight {$booking->provider_booking_id}")
                );
            }
        } catch (\Throwable $e) {
            FlightLogger::error('[FLIGHT-NOTIFY] Failed sending manual-ticketing alert to admin.', [
                'booking_id' => $booking->provider_booking_id,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    /**
     * Alert operations admin when a flight payment outcome is ambiguous and requires provider verification.
     */
    private function alertAdminAmbiguousFlightPayment(FlightBooking $booking, int $transactionId, string $totalAmount, string $reason): void
    {
        try {
            $adminEmail = Settings::get('admin_alert_email');
            if (!empty($adminEmail)) {
                Mail::raw(
                    "[RECONCILIATION REQUIRED] Ambiguous Wakanow flight payment outcome. Customer debit has been preserved (NOT auto-refunded).\n\n"
                    . "Booking ID: {$booking->provider_booking_id}\n"
                    . "PNR: {$booking->pnr_number}\n"
                    . "Transaction ID: #{$transactionId}\n"
                    . "User ID: {$booking->user_id}\n"
                    . "Debited Amount: NGN {$totalAmount}\n"
                    . "Reason: {$reason}\n\n"
                    . "Verify booking payment status directly in the Wakanow portal before settling or refunding.",
                    fn ($m) => $m->to($adminEmail)->subject("[RECONCILIATION REQUIRED] Flight {$booking->provider_booking_id}")
                );
            }
        } catch (\Throwable $e) {
            FlightLogger::error('[FLIGHT-NOTIFY] Failed sending ambiguous-payment alert to admin.', [
                'booking_id' => $booking->provider_booking_id,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    /**
     * List the authenticated user's flight bookings with filters.
     *
     * Query params:
     * - status: pending|confirmed|failed|failed_exception
     * - trip: upcoming|past|all (derived from departure_date vs today)
     * - search: matches booking id, pnr, airline, passenger name, departure/arrival code
     * - date_from / date_to: filter by departure_date (Y-m-d)
     * - per_page: 1-100 (default 15)
     */
    public function bookings(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'status' => 'sometimes|in:pending,paid_ticketing_pending,confirmed,needs_reconciliation,failed,failed_exception,refund_processing,refunded',
                'trip' => 'sometimes|in:upcoming,past,all',
                'search' => 'sometimes|string|max:100',
                'date_from' => 'sometimes|date',
                'date_to' => 'sometimes|date|after_or_equal:date_from',
                'per_page' => 'sometimes|integer|min:1|max:100',
            ]);

            $query = FlightBooking::forUser($request->user()->id)
                ->orderByDesc('created_at');

            if (!empty($validated['status'])) {
                $query->where('status', $validated['status']);
            }

            $trip = $validated['trip'] ?? 'all';
            if ($trip === 'upcoming') {
                $query->upcoming();
            } elseif ($trip === 'past') {
                $query->past();
            }

            if (!empty($validated['date_from'])) {
                $query->whereDate('departure_date', '>=', $validated['date_from']);
            }

            if (!empty($validated['date_to'])) {
                $query->whereDate('departure_date', '<=', $validated['date_to']);
            }

            if (!empty($validated['search'])) {
                $search = $validated['search'];
                $query->where(function ($q) use ($search) {
                    $q->where('provider_booking_id', 'LIKE', "%{$search}%")
                        ->orWhere('pnr_number', 'LIKE', "%{$search}%")
                        ->orWhere('airline_name', 'LIKE', "%{$search}%")
                        ->orWhere('lead_passenger_name', 'LIKE', "%{$search}%")
                        ->orWhere('departure_code', 'LIKE', "%{$search}%")
                        ->orWhere('arrival_code', 'LIKE', "%{$search}%");
                });
            }

            $perPage = $validated['per_page'] ?? 15;
            $bookings = $query->paginate($perPage);

            return response()->json([
                'success' => true,
                'message' => 'Flight bookings retrieved',
                'data' => $bookings->items(),
                'pagination' => [
                    'current_page' => $bookings->currentPage(),
                    'per_page' => $bookings->perPage(),
                    'total' => $bookings->total(),
                    'last_page' => $bookings->lastPage(),
                ],
            ], 200);
        } catch (ValidationException $e) {
            return Utility::outputData(false, 'Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            FlightLogger::error("Flight bookings fetch error", ['error' => $e->getMessage()]);
            return Utility::outputData(false, 'Unable to fetch flight bookings', [], 500);
        }
    }

    /**
     * Get a single booking belonging to the authenticated user.
     * Identifier can be the local id, provider booking id, or pnr number.
     */
    public function bookingDetails(Request $request, string $identifier): JsonResponse
    {
        try {
            $booking = FlightBooking::forUser($request->user()->id)
                ->where(function ($q) use ($identifier) {
                    $q->where('id', $identifier)
                        ->orWhere('provider_booking_id', $identifier)
                        ->orWhere('pnr_number', $identifier);
                })
                ->first();

            if (!$booking) {
                return Utility::outputData(false, 'Flight booking not found', [], 404);
            }

            return response()->json([
                'success' => true,
                'message' => 'Flight booking retrieved',
                'data' => $booking,
            ], 200);
        } catch (\Throwable $e) {
            FlightLogger::error("Flight booking details error", [
                'error' => $e->getMessage(),
                'identifier' => $identifier,
            ]);
            return Utility::outputData(false, 'Unable to fetch flight booking', [], 500);
        }
    }

    /**
     * Send booking invoice email to user
     */
    private function sendBookingInvoice($userId, $bookingData, $amount, $charges): void
    {
        try {
            $user = User::find($userId);

            $flightSummary = $bookingData['FlightBookingSummary'] ?? [];
            $flightDetails = $flightSummary['FlightSummaryModel']['FlightCombination'] ?? [];
            $travellers = $flightSummary['TravellerDetails'] ?? [];
            $leadPassenger = $travellers[0] ?? [];
            $paymentDetails = $bookingData['BookingPaymentDetails'] ?? [];

            $invoiceData = [
                'invoice_number' => $bookingData['BookingId'] ?? 'N/A',
                'booking_status' => $bookingData['BookingStatusDetails']['BookingStatus'] ?? 'N/A',
                'booking_date' => $flightSummary['PnrDate'] ?? now()->toDateTimeString(),
                'pnr_number' => $flightSummary['PnrReferenceNumber'] ?? 'N/A',

                'lead_passenger' => [
                    'name' => trim(($leadPassenger['Title'] ?? '') . ' ' .
                        ($leadPassenger['FirstName'] ?? '') . ' ' .
                        ($leadPassenger['MiddleName'] ?? '') . ' ' .
                        ($leadPassenger['LastName'] ?? '')),
                    'email' => $leadPassenger['Email'] ?? $user->email,
                    'phone' => $leadPassenger['PhoneNumber'] ?? 'N/A',
                    'address' => $leadPassenger['Address'] ?? $leadPassenger['Country'] ?? 'N/A',
                ],

                'other_passengers' => array_slice(array_map(function($passenger) {
                    return trim(($passenger['Title'] ?? '') . ' ' .
                        ($passenger['FirstName'] ?? '') . ' ' .
                        ($passenger['MiddleName'] ?? '') . ' ' .
                        ($passenger['LastName'] ?? ''));
                }, $travellers), 1),

                'flights' => array_map(function($flight) {
                    $leg = $flight['FlightLegs'][0] ?? [];
                    return [
                        'airline' => $flight['AirlineName'] ?? 'N/A',
                        'flight_number' => $flight['Name'] ?? 'N/A',
                        'cabin_class' => $leg['CabinClassName'] ?? 'N/A',
                        'booking_class' => $leg['BookingClass'] ?? 'N/A',
                        'departure_location' => $flight['DepartureName'] ?? 'N/A',
                        'departure_code' => $flight['DepartureCode'] ?? 'N/A',
                        'departure_date' => isset($flight['DepartureTime']) ?
                            date('Y-m-d', strtotime($flight['DepartureTime'])) : 'N/A',
                        'departure_time' => isset($flight['DepartureTime']) ?
                            date('H:i', strtotime($flight['DepartureTime'])) : 'N/A',
                        'arrival_location' => $flight['ArrivalName'] ?? 'N/A',
                        'arrival_code' => $flight['ArrivalCode'] ?? 'N/A',
                        'arrival_date' => isset($flight['ArrivalTime']) ?
                            date('Y-m-d', strtotime($flight['ArrivalTime'])) : 'N/A',
                        'arrival_time' => isset($flight['ArrivalTime']) ?
                            date('H:i', strtotime($flight['ArrivalTime'])) : 'N/A',
                    ];
                }, $flightDetails['FlightModels'] ?? []),

                'price_details' => [
                    'amount_paid' => number_format($amount, 2),
                    'charges' => number_format($charges, 2),
                    'total' => number_format($amount + $charges, 2),
                    'currency' => $paymentDetails['TotalPrice']['CurrencyCode'] ?? 'NGN',
                    'payment_status' => $paymentDetails['PaymentStatus'] ?? 'N/A',
                    'payment_method' => $paymentDetails['PaymentMethodName'] ?? 'N/A',
                ],
            ];

            Mail::to($invoiceData['lead_passenger']['email'])
                ->send(new FlightBookingInvoice($invoiceData));


        } catch (\Exception $e) {
            FlightLogger::error("Failed to send invoice email", [
                'error' => $e->getMessage(),
                'booking_id' => $bookingData['BookingId'] ?? 'Unknown',
            ]);
        }
    }


    /**
     * Get wallet balance
     */
    public
    function walletBalance(): JsonResponse
    {
        try {
            $response = $this->flightService->walletBalance();

            return $this->handleApiResponse($response, 'Wallet balance retrieved');

        } catch (\Exception $e) {
            FlightLogger::error("Error fetching wallet balance", ['error' => $e->getMessage()]);
            return Utility::outputData(false, 'Unable to fetch wallet balance', [], 500);
        }
    }


    /**
     * Unified API response handler
     */
    private function handleApiResponse(array $response, string $defaultMessage): JsonResponse
    {
        $isSuccess = $response['success'] ?? false;
        $statusCode = $response['status_code'] ?? ($isSuccess ? 200 : 400);

        if (!$isSuccess) {
            FlightLogger::error("API Error Response", [
                'message' => $response['message'] ?? $defaultMessage,
                'status_code' => $statusCode,
                'data' => $response['data'] ?? []
            ]);

            return response()->json([
                'success' => false,
                'message' => $response['message'] ?? 'An error occurred while processing your request',
                'data' => $response['data'] ?? [],
            ], $statusCode);
        }

        $output = [
            'success'     => true,
            'message'     => $response['message'] ?? $defaultMessage,
            'data'        => $response['data'] ?? [],
        ];

        $extras = collect($response)->except(['success', 'message', 'data', 'status_code'])->all();
        $output = array_merge($output, $extras);

        return response()->json($output, $statusCode);
    }

    /**
     * Store or update a flight transaction record.
     */
    private function storeFlightTransaction(
        int $userId,
        string $reference,
        float $amount,
        string $status,
        array $flightDetails,
        ?string $idempotencyKey = null
    ): FlightTransaction {
        $data = [
            'user_id' => $userId,
            'amount' => $amount,
            'status' => $status,
            'flight_details' => $flightDetails,
        ];

        if ($idempotencyKey !== null) {
            $data['idempotency_key'] = $idempotencyKey;
        }

        return FlightTransaction::updateOrCreate(
            ['reference' => $reference],
            $data
        );
    }

    /**
     * Persist the provider booking response as a first-class booking record.
     */
    private function storeFlightBooking(int $userId, array $validated, array $bookingData): FlightBooking
    {
        $details = $this->extractTripDetails($validated, $bookingData);

        return FlightBooking::updateOrCreate(
            ['provider_booking_id' => $details['provider_booking_id']],
            array_merge(['user_id' => $userId, 'status' => FlightBooking::STATUS_PENDING], $details)
        );
    }

    /**
     * Ensure a booking row exists before ticketing (covers legacy bookings
     * created before persistence was introduced).
     */
    private function ensureFlightBookingExists(int $userId, string $bookingId, ?string $pnrNumber = null): FlightBooking
    {
        $booking = FlightBooking::where('provider_booking_id', $bookingId)->first();

        if ($booking) {
            if ($pnrNumber && !$booking->pnr_number) {
                $booking->update(['pnr_number' => $pnrNumber]);
            }

            return $booking->refresh();
        }

        return FlightBooking::create([
            'user_id' => $userId,
            'provider_booking_id' => $bookingId,
            'pnr_number' => $pnrNumber,
            'status' => FlightBooking::STATUS_PENDING,
        ]);
    }

    /**
     * Mark a booking as confirmed after successful ticketing.
     */
    private function markFlightBookingConfirmed(
        string $bookingId,
        array $ticketData,
        float $amount,
        float $charges
    ): void {
        try {
            $booking = FlightBooking::where('provider_booking_id', $bookingId)->first();

            if (!$booking) {
                return;
            }

            $details = $this->extractTripDetails([], $ticketData);

            $update = [
                'status' => FlightBooking::STATUS_CONFIRMED,
                'ticket_data' => $ticketData,
                'amount' => $amount,
                'charges' => $charges,
                'total_amount' => $amount + $charges,
            ];

            foreach (['pnr_number', 'airline_name', 'departure_code', 'arrival_code', 'departure_name', 'arrival_name', 'departure_date', 'return_date', 'currency'] as $field) {
                if (!empty($details[$field])) {
                    $update[$field] = $details[$field];
                }
            }

            if (!empty($details['flight_details'])) {
                $update['flight_details'] = $details['flight_details'];
            }

            $booking->update($update);
        } catch (\Throwable $e) {
            FlightLogger::error("Flight booking confirm update failed", [
                'error' => $e->getMessage(),
                'booking_id' => $bookingId,
            ]);
        }
    }

    /**
     * Update booking status on ticketing failure.
     */
    private function markFlightBookingStatus(string $bookingId, string $status, ?array $ticketData = null): void
    {
        try {
            $booking = FlightBooking::where('provider_booking_id', $bookingId)->first();

            if (!$booking) {
                return;
            }

            $update = ['status' => $status];

            if (is_array($ticketData)) {
                $update['ticket_data'] = $ticketData;
            }

            $booking->update($update);
        } catch (\Throwable $e) {
            FlightLogger::error("Flight booking status update failed", [
                'error' => $e->getMessage(),
                'booking_id' => $bookingId,
            ]);
        }
    }

    /**
     * Pull the important, filterable trip details out of the
     * book/ticket request + provider response (defensively).
     */
    private function extractTripDetails(array $validated, array $data): array
    {
        $providerBookingId = $data['BookingId']
            ?? $validated['BookingId']
            ?? $data['bookingId']
            ?? null;

        $summary = $data['FlightBookingSummary'] ?? $data['flightBookingSummary'] ?? [];
        $combination = $summary['FlightSummaryModel']['FlightCombination'] ?? [];
        $flightModels = $combination['FlightModels'] ?? $data['FlightModels'] ?? [];
        $firstFlight = $flightModels[0] ?? [];
        $secondFlight = $flightModels[1] ?? [];

        $passengers = $validated['PassengerDetails']
            ?? $summary['TravellerDetails']
            ?? $data['TravellerDetails']
            ?? [];
        $leadPassenger = $passengers[0] ?? [];

        $paymentDetails = $data['BookingPaymentDetails'] ?? $data['bookingPaymentDetails'] ?? [];
        $totalPrice = $paymentDetails['TotalPrice'] ?? $data['TotalPrice'] ?? [];

        $departureDate = $firstFlight['DepartureTime']
            ?? $summary['PnrDate']
            ?? $validated['TravelDate']
            ?? null;

        $returnDate = $secondFlight['DepartureTime']
            ?? $validated['ReturningDate']
            ?? null;

        $leadName = trim(implode(' ', array_filter([
            $leadPassenger['Title'] ?? '',
            $leadPassenger['FirstName'] ?? '',
            $leadPassenger['MiddleName'] ?? '',
            $leadPassenger['LastName'] ?? '',
        ])));

        return [
            'provider_booking_id' => $providerBookingId,
            'pnr_number' => $summary['PnrReferenceNumber']
                ?? $data['PnrNumber']
                ?? $data['PnrReferenceNumber']
                ?? $data['pnrNumber']
                ?? null,
            'airline_name' => $firstFlight['AirlineName'] ?? null,
            'departure_code' => $firstFlight['DepartureCode'] ?? null,
            'arrival_code' => $firstFlight['ArrivalCode'] ?? null,
            'departure_name' => $firstFlight['DepartureName'] ?? null,
            'arrival_name' => $firstFlight['ArrivalName'] ?? null,
            'departure_date' => $this->safeParseDate($departureDate),
            'return_date' => $this->safeParseDate($returnDate),
            'passenger_count' => is_array($passengers) ? max(count($passengers), 1) : 1,
            'lead_passenger_name' => $leadName !== '' ? $leadName : null,
            'lead_passenger_email' => $leadPassenger['Email'] ?? null,
            'currency' => $totalPrice['CurrencyCode'] ?? 'NGN',
            'passengers' => is_array($passengers) ? array_values($passengers) : null,
            'flight_details' => !empty($combination) ? $combination : (!empty($flightModels) ? ['FlightModels' => $flightModels] : null),
            'booking_data' => $data,
        ];
    }

    private function safeParseDate(mixed $value): ?string
    {
        if (empty($value)) {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateTimeString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Get airports list (raw debug)
     */
    public function airportsRaw(): JsonResponse
    {
        try {
            $response = $this->flightService->getAirports();

            return Utility::outputData(
                $response['success'],
                $response['message'],
                $response['data'] ?? [],
                $response['status_code'] ?? ($response['success'] ? 200 : 400)
            );

        } catch (\Exception $e) {
            FlightLogger::error("Error fetching airports (raw)", ['error' => $e->getMessage()]);
            return Utility::outputData(false, 'Unable to fetch airports list', [], 500);
        }
    }

}
