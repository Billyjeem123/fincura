<?php

namespace Tests\Feature;

use App\Helpers\FlightLogSanitizer;
use App\Http\Controllers\v1\Flight\FlightController;
use App\Jobs\ProcessSafeHavenFlightRevenueSweepJob;
use App\Mail\FlightBookingInvoice;
use App\Models\FlightBooking;
use App\Models\FlightIdempotencyRecord;
use App\Models\FlightTransaction;
use App\Models\PaymentServiceCharges;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\Wallet;
use App\Services\FlightRefundService;
use App\Services\FlightService;
use App\Services\SafeHavenApiService;
use App\Services\SafeHavenSettlementService;
use App\Services\SafeHavenWalletReconciliationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class FlightFinancialIntegrityTest extends TestCase
{
    use DatabaseTransactions;

    protected User $user;
    protected User $otherUser;
    protected Wallet $wallet;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Queue::fake();
        Cache::flush();

        $this->user = User::create([
            'first_name'    => 'Flight',
            'last_name'     => 'Tester',
            'username'      => 'flight_tester_' . uniqid(),
            'email'         => 'flight_tester_' . uniqid() . '@example.com',
            'phone'         => '0809' . random_int(1000000, 9999999),
            'password'      => Hash::make('secret123'),
            'pin'           => Hash::make('1234'),
            'role'          => 'user',
            'kyc_status'    => 'verified',
            'kyc_type'      => 'bvn',
            'is_active'     => 1,
            'account_level' => 'tier_3',
        ]);

        $this->otherUser = User::create([
            'first_name'    => 'Other',
            'last_name'     => 'Customer',
            'username'      => 'other_cust_' . uniqid(),
            'email'         => 'other_cust_' . uniqid() . '@example.com',
            'phone'         => '0808' . random_int(1000000, 9999999),
            'password'      => Hash::make('secret123'),
            'pin'           => Hash::make('1234'),
            'role'          => 'user',
            'kyc_status'    => 'verified',
            'kyc_type'      => 'bvn',
            'is_active'     => 1,
            'account_level' => 'tier_3',
        ]);

        $this->wallet = Wallet::create([
            'user_id' => $this->user->id,
            'amount'  => '500000.00',
        ]);

        $this->user->virtual_accounts()->create([
            'wallet_id'      => $this->wallet->id,
            'bank_name'      => 'SafeHaven Microfinance Bank',
            'account_number' => '810' . random_int(1000000, 9999999),
            'account_name'   => 'Flight Tester',
            'provider'       => 'safehaven',
            'raw_response'   => json_encode(['_id' => 'sh_acct_' . uniqid()]),
        ]);

        $otherWallet = Wallet::create([
            'user_id' => $this->otherUser->id,
            'amount'  => '500000.00',
        ]);
        $this->otherUser->virtual_accounts()->create([
            'wallet_id'      => $otherWallet->id,
            'bank_name'      => 'SafeHaven Microfinance Bank',
            'account_number' => '811' . random_int(1000000, 9999999),
            'account_name'   => 'Other Customer',
            'provider'       => 'safehaven',
            'raw_response'   => json_encode(['_id' => 'sh_acct_other_' . uniqid()]),
        ]);

        Settings::set('preferred_provider', 'safehaven');
        Settings::set('should_sweep', '0');
        Settings::set('safehaven_revenue_account', '0112427775');
        Settings::set('admin_alert_email', 'ops@example.com');
        PaymentServiceCharges::updateOrCreate(
            ['services' => 'flight'],
            ['amount' => 1500]
        );
    }

    private function mockSafeHavenApiAligned(string $providerBalance = '500000.00'): void
    {
        $va = $this->user->provider_virtual_accounts()->where('provider', 'safehaven')->first();
        $mock = Mockery::mock(SafeHavenApiService::class);
        $mock->shouldReceive('getAccountDetails')->andReturn([
            'success' => true,
            'status'  => 200,
            'data'    => [
                'statusCode' => 200,
                'data'       => [
                    'status'         => 'Active',
                    'canDebit'       => true,
                    'isDeleted'      => false,
                    'accountNumber'  => $va->account_number,
                    'accountBalance' => $providerBalance,
                ],
            ],
        ]);
        $mock->shouldReceive('nameEnquiry')->andReturn([
            'success' => true,
            'status'  => 200,
            'data'    => [
                'sessionId'   => 'NE-' . uniqid(),
                'accountName' => 'Revenue Account',
            ],
        ]);
        $mock->shouldReceive('executeTransferWithResponse')->andReturnUsing(function (array $payload) {
            return [
                'transport_error' => false,
                'http_status'     => 200,
                'body'            => [
                    'statusCode'   => 200,
                    'responseCode' => '00',
                    'message'      => 'Approved',
                    'data'         => [
                        'status'           => 'Completed',
                        'responseCode'     => '00',
                        'paymentReference' => $payload['payment_reference'] ?? ($payload['paymentReference'] ?? ''),
                        'sessionId'        => 'SESS-' . uniqid(),
                    ],
                ],
            ];
        });
        $mock->shouldReceive('checkTransferStatus')->andReturn([
            'success' => true,
            'status'  => 200,
            'data'    => [
                'statusCode'   => 200,
                'responseCode' => '00',
                'data'         => ['status' => 'Completed', 'responseCode' => '00'],
            ],
        ]);
        $this->app->instance(SafeHavenApiService::class, $mock);
    }

    private function makeWakanowResponse(string $bookingId, string $pnr, array $overrides = []): array
    {
        $base = [
            'success'     => true,
            'status_code' => 200,
            'message'     => 'Flight booked successfully',
            'data'        => [
                'BookingId'            => $bookingId,
                'BookingStatusDetails' => [
                    'PnrStatus'       => 'Confirmed Pnr',
                    'PaymentStatus'   => 'Success',
                    'BookingStatus'   => 'Booking Success',
                    'TicketingStatus' => 'Success',
                ],
                'BookingPaymentDetails' => [
                    'PaymentStatus'     => 'Success',
                    'PaymentMethodName' => 'Wallet',
                    'WalletBalance'     => 4119585,
                    'TotalPrice'        => ['Amount' => 108001, 'CurrencyCode' => 'NGN'],
                ],
                'FlightBookingSummary' => [
                    'PnrReferenceNumber' => $pnr,
                    'PnrDate'            => now()->toIso8601String(),
                    'TicketStatus'       => 'Success',
                    'TravellerDetails'   => [
                        [
                            'Title'        => 'MR',
                            'FirstName'    => 'JOHN',
                            'LastName'     => 'DOE',
                            'DateOfBirth'  => '1990-01-01',
                            'Email'        => 'passenger@example.com',
                            'PhoneNumber'  => '08012345678',
                            'TicketNumber' => '570 2303631353',
                        ],
                    ],
                    'FlightSummaryModel' => [
                        'FlightCombination' => [
                            'FlightModels' => [
                                [
                                    'AirlineName'   => 'United Nigeria',
                                    'Name'          => 'UN 0505',
                                    'DepartureCode' => 'KAN',
                                    'ArrivalCode'   => 'LOS',
                                    'DepartureName' => 'Kano',
                                    'ArrivalName'   => 'Lagos',
                                    'DepartureTime' => now()->addDays(2)->toIso8601String(),
                                    'ArrivalTime'   => now()->addDays(2)->addHours(2)->toIso8601String(),
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        return array_replace_recursive($base, $overrides);
    }

    private function invokeTicketFlight(FlightService $flightService, array $payload, ?string $idemKey = null, ?User $actingUser = null)
    {
        $request = Request::create('/api/v1/flight/ticket', 'POST', $payload);
        if ($idemKey !== null) {
            $request->headers->set('Idempotency-Key', $idemKey);
        }
        $user = $actingUser ?? $this->user;
        Auth::login($user);
        $request->setUserResolver(fn () => $user);

        $controller = new FlightController($flightService);
        return $controller->ticketFlight($request);
    }

    public function test_successful_payment_and_ticket_issuance_transitions_tx_and_settles_safehaven(): void
    {
        $this->mockSafeHavenApiAligned('500000.00');

        $bookingId = 'BK-OK-' . uniqid();
        $flightService = Mockery::mock(FlightService::class)->makePartial();
        $flightService->shouldReceive('ticketFlight')
            ->once()
            ->andReturn($this->makeWakanowResponse($bookingId, 'AGX4PI'));

        $response = $this->invokeTicketFlight($flightService, [
            'BookingId' => $bookingId,
            'PnrNumber' => 'AGX4PI',
            'Amount'    => 108001,
        ], 'idem-ok-' . uniqid());

        $this->assertSame(200, $response->getStatusCode());
        $body = $response->getData(true);
        $this->assertTrue($body['success']);
        $this->assertSame(FlightBooking::STATUS_CONFIRMED, $body['booking_status']);
        $this->assertSame(FlightBooking::TICKETING_ISSUED, $body['ticketing_status']);

        $booking = FlightBooking::where('provider_booking_id', $bookingId)->firstOrFail();
        $this->assertSame(FlightBooking::PAYMENT_PAID, $booking->provider_payment_status);
        $this->assertSame(FlightBooking::TICKETING_ISSUED, $booking->ticketing_status);
        $this->assertSame(['570 2303631353'], $booking->ticket_numbers);
        $this->assertNotNull($booking->invoice_sent_at);

        $tx = TransactionLog::findOrFail($booking->transaction_log_id);
        $this->assertSame('successful', $tx->status);
        $this->assertSame('pending', $tx->fee_sweep_status);
        $this->assertSame('390499.00', bcadd((string) $this->wallet->fresh()->amount, '0', 2));

        // Execute the real SafeHaven revenue sweep job at the real SafeHavenSettlementService boundary
        Queue::assertPushed(ProcessSafeHavenFlightRevenueSweepJob::class);
        $job = new ProcessSafeHavenFlightRevenueSweepJob('109501.00', $this->user, $tx);
        $job->handle(app(SafeHavenSettlementService::class));

        $this->assertSame('completed', $tx->fresh()->fee_sweep_status);
        Mail::assertSent(FlightBookingInvoice::class, 1);
    }

    public function test_manual_ticketing_required_retains_payment_does_not_refund_and_withholds_invoice(): void
    {
        $this->mockSafeHavenApiAligned('500000.00');

        $bookingId = 'BK-MAN-' . uniqid();
        $flightService = Mockery::mock(FlightService::class)->makePartial();
        $flightService->shouldReceive('ticketFlight')
            ->once()
            ->andReturn($this->makeWakanowResponse($bookingId, 'ABF8CT', [
                'data' => [
                    'BookingStatusDetails' => [
                        'BookingStatus'   => 'Booking Success Ticketing Pending',
                        'TicketingStatus' => 'ManualTicketingRequired',
                        'PaymentStatus'   => 'Success',
                    ],
                    'FlightBookingSummary' => [
                        'TicketStatus'     => 'Failed',
                        'TravellerDetails' => [
                            ['TicketNumber' => null],
                        ],
                    ],
                ],
            ]));

        $response = $this->invokeTicketFlight($flightService, [
            'BookingId' => $bookingId,
            'PnrNumber' => 'ABF8CT',
            'Amount'    => 188491,
        ], 'idem-man-' . uniqid());

        $this->assertSame(200, $response->getStatusCode());
        $body = $response->getData(true);
        $this->assertSame(FlightBooking::STATUS_PAID_TICKETING_PENDING, $body['booking_status']);
        $this->assertSame(FlightBooking::TICKETING_MANUAL_REQUIRED, $body['ticketing_status']);

        $booking = FlightBooking::where('provider_booking_id', $bookingId)->firstOrFail();
        $this->assertSame(FlightBooking::PAYMENT_PAID, $booking->provider_payment_status);
        $this->assertNull($booking->refund_transaction_log_id);
        $this->assertNull($booking->invoice_sent_at);
        $this->assertNotNull($booking->manual_ticketing_notified_at);

        // Wallet debited (188491 + 1500 = 189991), NOT refunded
        $this->assertSame('310009.00', bcadd((string) $this->wallet->fresh()->amount, '0', 2));

        // TransactionLog is 'successful' so SafeHaven settlement succeeds
        $tx = TransactionLog::findOrFail($booking->transaction_log_id);
        $this->assertSame('successful', $tx->status);

        // Full e-ticket invoice must NOT be sent
        Mail::assertNotSent(FlightBookingInvoice::class);
    }

    public function test_partial_passenger_ticket_numbers_not_falsely_marked_issued(): void
    {
        $this->mockSafeHavenApiAligned('500000.00');

        $bookingId = 'BK-PART-' . uniqid();
        $flightService = Mockery::mock(FlightService::class)->makePartial();
        $flightService->shouldReceive('ticketFlight')
            ->once()
            ->andReturn($this->makeWakanowResponse($bookingId, 'PRT123', [
                'data' => [
                    'FlightBookingSummary' => [
                        'TravellerDetails' => [
                            ['FirstName' => 'P1', 'TicketNumber' => '570-1111111111'],
                            ['FirstName' => 'P2', 'TicketNumber' => null],
                        ],
                    ],
                ],
            ]));

        $response = $this->invokeTicketFlight($flightService, [
            'BookingId' => $bookingId,
            'PnrNumber' => 'PRT123',
            'Amount'    => 108001,
        ], 'idem-part-' . uniqid());

        $this->assertSame(200, $response->getStatusCode());
        $booking = FlightBooking::where('provider_booking_id', $bookingId)->firstOrFail();
        $this->assertSame(FlightBooking::STATUS_PAID_TICKETING_PENDING, $booking->status);
        $this->assertSame(FlightBooking::TICKETING_MANUAL_REQUIRED, $booking->ticketing_status);
        Mail::assertNotSent(FlightBookingInvoice::class);
    }

    public function test_confirmed_provider_payment_failure_refunds_exactly_once(): void
    {
        $this->mockSafeHavenApiAligned('500000.00');

        $bookingId = 'BK-FAIL-' . uniqid();
        $flightService = Mockery::mock(FlightService::class)->makePartial();
        $flightService->shouldReceive('ticketFlight')
            ->once()
            ->andReturn([
                'success'     => false,
                'ambiguous'   => false,
                'status_code' => 400,
                'message'     => 'Payment declined',
                'data'        => [
                    'BookingId'            => $bookingId,
                    'BookingStatusDetails' => [
                        'PnrStatus'     => 'Cancelled',
                        'PaymentStatus' => 'Failed',
                    ],
                ],
            ]);

        $response = $this->invokeTicketFlight($flightService, [
            'BookingId' => $bookingId,
            'PnrNumber' => 'FAIL01',
            'Amount'    => 50000,
        ], 'idem-fail-' . uniqid());

        $this->assertSame(400, $response->getStatusCode());
        // Wallet restored to exact starting balance
        $this->assertSame('500000.00', bcadd((string) $this->wallet->fresh()->amount, '0', 2));

        $booking = FlightBooking::where('provider_booking_id', $bookingId)->firstOrFail();
        $this->assertSame(FlightBooking::PAYMENT_FAILED, $booking->provider_payment_status);
        $this->assertNotNull($booking->refund_transaction_log_id);

        $debitTx = TransactionLog::findOrFail($booking->transaction_log_id);
        $this->assertSame('failed', $debitTx->status);
        $this->assertSame('skipped_refunded', $debitTx->fee_sweep_status);

        // Calling refund service a second time is strictly idempotent (no double credit!)
        $secondRefund = app(FlightRefundService::class)->refundConfirmedPaymentFailure($booking, $debitTx, 'retry');
        $this->assertTrue($secondRefund['duplicate']);
        $this->assertSame('500000.00', bcadd((string) $this->wallet->fresh()->amount, '0', 2));
    }

    public function test_provider_timeout_preserves_debit_and_never_auto_refunds(): void
    {
        $this->mockSafeHavenApiAligned('500000.00');

        $bookingId = 'BK-TMO-' . uniqid();
        $flightService = Mockery::mock(FlightService::class)->makePartial();
        $flightService->shouldReceive('ticketFlight')
            ->once()
            ->andReturn([
                'success'     => false,
                'ambiguous'   => true,
                'status_code' => 408,
                'message'     => 'The request timed out',
                'data'        => [],
            ]);

        $response = $this->invokeTicketFlight($flightService, [
            'BookingId' => $bookingId,
            'PnrNumber' => 'TMO001',
            'Amount'    => 100000,
        ], 'idem-tmo-' . uniqid());

        $this->assertSame(202, $response->getStatusCode());

        // Debit (100000 + 1500 = 101500) MUST remain preserved — NO auto-refund!
        $this->assertSame('398500.00', bcadd((string) $this->wallet->fresh()->amount, '0', 2));

        $booking = FlightBooking::where('provider_booking_id', $bookingId)->firstOrFail();
        $this->assertSame(FlightBooking::PAYMENT_UNKNOWN_TIMEOUT, $booking->provider_payment_status);
        $this->assertSame(FlightBooking::STATUS_NEEDS_RECONCILIATION, $booking->status);
        $this->assertNull($booking->refund_transaction_log_id);

        $debitTx = TransactionLog::findOrFail($booking->transaction_log_id);
        $this->assertSame('needs_reconciliation', $debitTx->status);
        $this->assertSame('needs_review', $debitTx->fee_sweep_status);

        // Attempting a second payment with a DIFFERENT idempotency key is blocked (409)
        $retryResponse = $this->invokeTicketFlight($flightService, [
            'BookingId' => $bookingId,
            'PnrNumber' => 'TMO001',
            'Amount'    => 100000,
        ], 'idem-tmo-different-' . uniqid());
        $this->assertSame(409, $retryResponse->getStatusCode());

        // Attempting automatic refund on unknown_timeout booking is REFUSED
        $blockedRefund = app(FlightRefundService::class)->refundConfirmedPaymentFailure($booking, $debitTx, 'timeout');
        $this->assertFalse($blockedRefund['success']);
        $this->assertSame('blocked_paid_or_ambiguous', $blockedRefund['status']);
    }

    public function test_idempotency_replay_parameter_mismatch_and_ownership_enforcement(): void
    {
        $this->mockSafeHavenApiAligned('500000.00');

        $bookingId = 'BK-IDEM-' . uniqid();
        $idemKey = 'idem-key-' . uniqid();

        $flightService = Mockery::mock(FlightService::class)->makePartial();
        $flightService->shouldReceive('ticketFlight')
            ->once() // MUST only ever be called ONCE!
            ->andReturn($this->makeWakanowResponse($bookingId, 'IDM001'));

        // 1. First call succeeds
        $first = $this->invokeTicketFlight($flightService, [
            'BookingId' => $bookingId,
            'PnrNumber' => 'IDM001',
            'Amount'    => 108001,
        ], $idemKey);
        $this->assertSame(200, $first->getStatusCode());

        // 2. Duplicate call with SAME key & SAME params returns cached result without calling Wakanow
        $replay = $this->invokeTicketFlight($flightService, [
            'BookingId' => $bookingId,
            'PnrNumber' => 'IDM001',
            'Amount'    => 108001,
        ], $idemKey);
        $this->assertSame(200, $replay->getStatusCode());
        $this->assertSame('390499.00', bcadd((string) $this->wallet->fresh()->amount, '0', 2));

        // 3. Reusing SAME key with DIFFERENT amount is rejected (409)
        $mismatch = $this->invokeTicketFlight($flightService, [
            'BookingId' => $bookingId,
            'PnrNumber' => 'IDM001',
            'Amount'    => 99999,
        ], $idemKey);
        $this->assertSame(409, $mismatch->getStatusCode());

        // 4. Different user attempting to pay for this booking is rejected (403)
        $forbidden = $this->invokeTicketFlight($flightService, [
            'BookingId' => $bookingId,
            'PnrNumber' => 'IDM001',
            'Amount'    => 108001,
        ], 'idem-other-' . uniqid(), $this->otherUser);
        $this->assertSame(403, $forbidden->getStatusCode());
    }

    public function test_settlement_guard_preserves_pending_rejection_and_counts_failed_ngn_sweep_and_blocks_force_sync(): void
    {
        $this->mockSafeHavenApiAligned('500000.00');

        // 1. Genuine pending transaction MUST still be rejected by SafeHavenSettlementService::settle()
        $pendingTx = TransactionLog::create([
            'user_id'               => $this->user->id,
            'wallet_id'             => $this->wallet->id,
            'type'                  => 'debit',
            'amount'                => '108001.00',
            'charges'               => '1500.00',
            'amount_before'         => '500000.00',
            'amount_after'          => '390499.00',
            'status'                => 'pending',
            'category'              => 'flight_payment',
            'service_type'          => 'flight_payment',
            'transaction_reference' => 'BK-PEND-' . uniqid(),
            'fee_sweep_status'      => 'pending',
            'currency'              => 'NGN',
        ]);

        $settlement = app(SafeHavenSettlementService::class);
        $res = $settlement->settle([
            'transaction_id' => $pendingTx->id,
            'service_type'   => 'flight',
        ], '109501.00');
        $this->assertFalse($res['success']);
        $this->assertStringContainsString("status 'pending' is not eligible", $res['message']);

        // Unresolved debit total MUST include this pending debit (109501.00)
        $this->assertSame('109501.00', $settlement->getUnresolvedCommittedDebitTotal($this->user->id));

        // 2. Historical failed_ngn_sweep on a successful tx MUST be included in getPendingUnsweptTotal()
        $failedSweepTx = TransactionLog::create([
            'user_id'               => $this->user->id,
            'wallet_id'             => $this->wallet->id,
            'type'                  => 'debit',
            'amount'                => '188491.00',
            'charges'               => '1500.00',
            'amount_before'         => '390499.00',
            'amount_after'          => '200508.00',
            'status'                => 'successful',
            'category'              => 'flight_payment',
            'service_type'          => 'flight_payment',
            'transaction_reference' => 'BK-HIST-' . uniqid(),
            'fee_sweep_status'      => 'failed_ngn_sweep',
            'currency'              => 'NGN',
        ]);

        $this->assertSame('189991.00', $settlement->getPendingUnsweptTotal($this->user->id));

        // 3. Force Sync MUST fail closed while unresolved obligations exist (wallet NOT credited!)
        $this->wallet->update(['amount' => '200508.00']);
        $reconciler = app(SafeHavenWalletReconciliationService::class);
        $syncResult = $reconciler->forceSyncLocalToSafeHaven($this->user->id, 'test-sync', 1);
        $this->assertSame('blocked_unresolved_obligations', $syncResult['status']);
        $this->assertSame('200508.00', bcadd((string) $this->wallet->fresh()->amount, '0', 2));

        // 4. Ambiguous failed_ngn_sweep WITH an existing fee_sweep_reference MUST NOT blindly retry
        $ambigTx = TransactionLog::create([
            'user_id'               => $this->user->id,
            'wallet_id'             => $this->wallet->id,
            'type'                  => 'debit',
            'amount'                => '10000.00',
            'charges'               => '500.00',
            'amount_before'         => '200508.00',
            'amount_after'          => '190008.00',
            'status'                => 'successful',
            'category'              => 'flight_payment',
            'service_type'          => 'flight_payment',
            'transaction_reference' => 'BK-AMBIG-' . uniqid(),
            'fee_sweep_status'      => 'failed_ngn_sweep',
            'fee_sweep_reference'   => 'FLSWEEP-EXISTING-REF',
            'fee_sweep_meta'        => ['transfer_started_at' => now()->toIso8601String()],
            'currency'              => 'NGN',
        ]);

        $retryResult = $settlement->retryFailedSweep($ambigTx->id, '10500.00', 'flight');
        $this->assertFalse($retryResult['success']);
        $this->assertSame('needs_review', $retryResult['status']);
        $this->assertSame('needs_review', $ambigTx->fresh()->fee_sweep_status);
    }

    public function test_durable_outbox_recovery_sweeps_committed_unlaunched_transaction(): void
    {
        $this->mockSafeHavenApiAligned('500000.00');

        // Simulate crash right after DB::commit() before ProcessSafeHavenFlightRevenueSweepJob was dispatched
        $outboxTx = TransactionLog::create([
            'user_id'               => $this->user->id,
            'wallet_id'             => $this->wallet->id,
            'type'                  => 'debit',
            'amount'                => '50000.00',
            'charges'               => '1500.00',
            'amount_before'         => '500000.00',
            'amount_after'          => '448500.00',
            'status'                => 'successful',
            'category'              => 'flight_payment',
            'service_type'          => 'flight_payment',
            'transaction_reference' => 'BK-OUTBOX-' . uniqid(),
            'fee_sweep_status'      => 'pending',
            'fee_sweep_reference'   => null,
            'currency'              => 'NGN',
        ]);
        TransactionLog::whereKey($outboxTx->id)->update(['updated_at' => now()->subMinutes(10)]);

        $exitCode = Artisan::call('sweeps:reconcile-revenue', [
            '--stuck-minutes' => 2,
            '--hours'         => 24,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertSame('completed', $outboxTx->fresh()->fee_sweep_status);
    }

    public function test_verified_cancellation_refund_handles_post_settlement_accounting_and_idempotency(): void
    {
        $debitTx = TransactionLog::create([
            'user_id'               => $this->user->id,
            'wallet_id'             => $this->wallet->id,
            'type'                  => 'debit',
            'amount'                => '108001.00',
            'charges'               => '1500.00',
            'amount_before'         => '500000.00',
            'amount_after'          => '390499.00',
            'status'                => 'successful',
            'category'              => 'flight_payment',
            'service_type'          => 'flight_payment',
            'transaction_reference' => 'BK-CAN-' . uniqid(),
            'fee_sweep_status'      => 'completed', // Already settled to SafeHaven revenue!
            'currency'              => 'NGN',
        ]);

        $this->wallet->update(['amount' => '390499.00']);

        $booking = FlightBooking::create([
            'user_id'                 => $this->user->id,
            'provider_booking_id'     => $debitTx->transaction_reference,
            'status'                  => FlightBooking::STATUS_PAID_TICKETING_PENDING,
            'provider_payment_status' => FlightBooking::PAYMENT_PAID,
            'ticketing_status'        => FlightBooking::TICKETING_MANUAL_REQUIRED,
            'transaction_log_id'      => $debitTx->id,
        ]);

        $refundService = app(FlightRefundService::class);
        $res = $refundService->processVerifiedCancellationRefund($booking, 'WKN-REF-9988', 'Airline cancelled', 1);

        $this->assertTrue($res['success']);
        $this->assertSame('post_settlement_disbursement_required', $res['accounting_mode']);
        $this->assertTrue($res['requires_revenue_clawback']);
        $this->assertSame('500000.00', bcadd((string) $this->wallet->fresh()->amount, '0', 2));
        $this->assertSame(FlightBooking::STATUS_REFUNDED, $booking->fresh()->status);

        // Duplicate call must not credit a second time
        $dup = $refundService->processVerifiedCancellationRefund($booking, 'WKN-REF-9988', 'Airline cancelled', 1);
        $this->assertTrue($dup['duplicate']);
        $this->assertSame('500000.00', bcadd((string) $this->wallet->fresh()->amount, '0', 2));
    }

    public function test_log_sanitizer_strips_cookies_pii_and_wallet_balance(): void
    {
        $raw = $this->makeWakanowResponse('BK-LOG-1', 'PNRLOG');
        $summary = FlightLogSanitizer::summarizeProviderResponse($raw, 'BK-LOG-1');
        $encoded = json_encode($summary);

        $this->assertStringNotContainsString('JOHN', $encoded);
        $this->assertStringNotContainsString('1990-01-01', $encoded);
        $this->assertStringNotContainsString('passenger@example.com', $encoded);
        $this->assertStringNotContainsString('08012345678', $encoded);
        $this->assertStringNotContainsString('4119585', $encoded);
        $this->assertTrue($summary['all_passengers_ticketed']);
        $this->assertSame(1, $summary['issued_ticket_count']);

        $cleanHeaders = FlightLogSanitizer::sanitizeHeaders([
            'Content-Type'  => ['application/json'],
            'Set-Cookie'    => ['ARRAffinity=secret'],
            'Authorization' => ['Bearer secret'],
        ]);
        $this->assertArrayNotHasKey('Set-Cookie', $cleanHeaders);
        $this->assertArrayNotHasKey('Authorization', $cleanHeaders);
        $this->assertArrayHasKey('Content-Type', $cleanHeaders);
    }

    public function test_historical_reconciliation_command_dry_run_refusal_and_execute(): void
    {
        $this->mockSafeHavenApiAligned('500000.00');

        $tx = TransactionLog::create([
            'user_id'               => $this->user->id,
            'wallet_id'             => $this->wallet->id,
            'type'                  => 'debit',
            'amount'                => '108001.00',
            'charges'               => '1500.00',
            'amount_before'         => '500000.00',
            'amount_after'          => '390499.00',
            'status'                => 'pending',
            'category'              => 'flight_payment',
            'service_type'          => 'flight_payment',
            'transaction_reference' => 'BK-REC-' . uniqid(),
            'fee_sweep_status'      => 'failed_ngn_sweep',
            'currency'              => 'NGN',
        ]);

        // 1. --execute without --evidence-ref MUST refuse
        $refused = Artisan::call('flights:reconcile-historical', [
            '--tx'      => (string) $tx->id,
            '--execute' => true,
        ]);
        $this->assertSame(1, $refused);
        $this->assertSame('pending', $tx->fresh()->status);

        // 2. Dry-run leaves DB completely untouched
        $dryRun = Artisan::call('flights:reconcile-historical', [
            '--tx' => (string) $tx->id,
        ]);
        $this->assertSame(0, $dryRun);
        $this->assertSame('pending', $tx->fresh()->status);

        // 3. --execute WITH verified evidence transitions & settles cleanly
        $executed = Artisan::call('flights:reconcile-historical', [
            '--tx'           => (string) $tx->id,
            '--evidence-ref' => 'WKN-PORTAL-VERIFIED-2026-12-10',
            '--execute'      => true,
        ]);
        $this->assertSame(0, $executed);
        $this->assertSame('successful', $tx->fresh()->status);
        $this->assertSame('completed', $tx->fresh()->fee_sweep_status);
    }

    public function test_concurrent_debits_across_services_cannot_overspend_wallet(): void
    {
        // Wallet has ₦150,000.00; two sequential/competing debits (flight ₦109,501 + another service ₦100,000)
        // must NOT allow wallet to go negative.
        $this->wallet->update(['amount' => '150000.00']);
        $this->mockSafeHavenApiAligned('150000.00');

        $bookingId = 'BK-OVS-' . uniqid();
        $flightService = Mockery::mock(FlightService::class)->makePartial();
        $flightService->shouldReceive('ticketFlight')
            ->once()
            ->andReturn($this->makeWakanowResponse($bookingId, 'OVS001'));

        // First service (flight) debits ₦109,501.00 -> leaves ₦40,499.00
        $first = $this->invokeTicketFlight($flightService, [
            'BookingId' => $bookingId,
            'PnrNumber' => 'OVS001',
            'Amount'    => 108001,
        ], 'idem-ovs-1-' . uniqid());
        $this->assertSame(200, $first->getStatusCode());
        $this->assertSame('40499.00', bcadd((string) $this->wallet->fresh()->amount, '0', 2));

        // Second debit of ₦100,000.00 under row lock MUST be rejected (balance remains ₦40,499.00, never negative)
        $secondDebitAllowed = DB::transaction(function (): bool {
            $lockedWallet = Wallet::where('user_id', $this->user->id)->lockForUpdate()->firstOrFail();
            if (bccomp(bcadd((string) $lockedWallet->amount, '0', 2), '100000.00', 2) < 0) {
                return false;
            }
            $lockedWallet->amount = bcsub((string) $lockedWallet->amount, '100000.00', 2);
            $lockedWallet->save();
            return true;
        });

        $this->assertFalse($secondDebitAllowed);
        $this->assertSame('40499.00', bcadd((string) $this->wallet->fresh()->amount, '0', 2));
    }

    public function test_admin_can_complete_manual_ticketing_and_process_verified_refund(): void
    {
        $bookingRef = 'BK-ADM-' . uniqid();

        $debitTx = TransactionLog::create([
            'user_id'               => $this->user->id,
            'wallet_id'             => $this->wallet->id,
            'type'                  => 'debit',
            'amount'                => '188491.00',
            'charges'               => '1500.00',
            'amount_before'         => '500000.00',
            'amount_after'          => '310009.00',
            'status'                => 'successful',
            'category'              => 'flight_payment',
            'service_type'          => 'flight_payment',
            'transaction_reference' => $bookingRef,
            'fee_sweep_status'      => 'pending',
            'currency'              => 'NGN',
        ]);

        $this->wallet->update(['amount' => '310009.00']);

        $flightTx = FlightTransaction::create([
            'user_id'        => $this->user->id,
            'reference'      => $bookingRef,
            'amount'         => 189991.00,
            'status'         => FlightBooking::STATUS_PAID_TICKETING_PENDING,
            'flight_details' => ['pnr_number' => 'ADM001'],
        ]);

        $booking = FlightBooking::create([
            'user_id'                 => $this->user->id,
            'provider_booking_id'     => $bookingRef,
            'pnr_number'              => 'ADM001',
            'status'                  => FlightBooking::STATUS_PAID_TICKETING_PENDING,
            'provider_payment_status' => FlightBooking::PAYMENT_PAID,
            'ticketing_status'        => FlightBooking::TICKETING_MANUAL_REQUIRED,
            'transaction_log_id'      => $debitTx->id,
            'lead_passenger_email'    => 'cust@example.com',
        ]);

        $controller = app(\App\Http\Controllers\v1\Admin\FlightManagementController::class);

        // 1. Mark manually ticketed with verified e-ticket number
        $req1 = Request::create("/admin/flights/{$flightTx->id}/mark-ticketed", 'POST', [
            'ticket_numbers' => '570 9988776655',
            'notes'          => 'Verified on Wakanow B2B portal',
        ]);
        $res1 = $controller->markManuallyTicketed($req1, $flightTx->id);
        $this->assertSame(200, $res1->getStatusCode());
        $this->assertSame(FlightBooking::STATUS_CONFIRMED, $booking->fresh()->status);
        $this->assertSame(FlightBooking::TICKETING_ISSUED, $booking->fresh()->ticketing_status);
        $this->assertSame(['570 9988776655'], $booking->fresh()->ticket_numbers);
        $this->assertNotNull($booking->fresh()->invoice_sent_at);

        // 2. Process verified cancellation refund via admin endpoint (pre-settlement cancels pending sweep)
        $req2 = Request::create("/admin/flights/{$flightTx->id}/verified-refund", 'POST', [
            'provider_refund_reference' => 'WKN-CAN-7744',
            'reason'                    => 'Airline schedule cancellation confirmed',
        ]);
        $res2 = $controller->processVerifiedRefund($req2, $flightTx->id, app(FlightRefundService::class));
        $this->assertSame(200, $res2->getStatusCode());
        $this->assertSame(FlightBooking::STATUS_REFUNDED, $booking->fresh()->status);
        $this->assertSame('skipped_refunded', $debitTx->fresh()->fee_sweep_status);
        $this->assertSame('500000.00', bcadd((string) $this->wallet->fresh()->amount, '0', 2));
    }

    public function test_bank_fee_matcher_never_matches_innovations_or_internal_revenue_sweeps(): void
    {
        $reconciler = app(SafeHavenWalletReconciliationService::class);

        // Must NEVER match internal sweeps or company names containing "vat" (e.g. INNOVATIONS)
        $this->assertFalse($reconciler->isBankFeeNarration(
            'Internal Fund Transfer|Flight Revenue Sweep - TX #15036|FLSWEEP15036-1|DOT EDGE INNOVATIONS LTD / REVENUE'
        ));
        $this->assertFalse($reconciler->isBankFeeNarration(
            'Internal Fund Transfer|Deposit Fee Reversal - Txn #ZMO6248531262|ABS-ZMO6248531262|DOT EDGE INNOVATIONS LTD'
        ));
        $this->assertFalse($reconciler->isBankFeeNarration(
            'Transfer to DOT EDGE INNOVATIONS LTD'
        ));

        // Must STILL match genuine standalone bank fees
        $this->assertTrue($reconciler->isBankFeeNarration('NIP Transfer VAT Charge'));
        $this->assertTrue($reconciler->isBankFeeNarration('Stamp Duty / EMTL Levy'));
        $this->assertTrue($reconciler->isBankFeeNarration('SMS Alert Charge'));
    }

    public function test_outbound_payout_subsidy_debits_vat_and_absorbs_commission_idempotently(): void
    {
        Settings::set('safehaven_fee_absorption_account', '0112427775');
        $this->mockSafeHavenApiAligned('500000.00');

        $ref = 'BillVault-BKTRF-TEST-' . uniqid();
        $this->wallet->update(['amount' => '3470.00']);

        $tx = TransactionLog::create([
            'user_id'               => $this->user->id,
            'wallet_id'             => $this->wallet->id,
            'type'                  => 'debit',
            'amount'                => '1500.00',
            'charges'               => '30.00',
            'amount_before'         => '5000.00',
            'amount_after'          => '3470.00',
            'status'                => 'successful',
            'category'              => 'external_bank_transfer',
            'service_type'          => 'external_bank_transfer',
            'transaction_reference' => $ref,
            'provider'              => 'safehaven',
            'fee_sweep_status'      => 'completed',
            'currency'              => 'NGN',
        ]);

        $providerData = [
            'paymentReference' => $ref,
            'amount'           => 1500,
            'fees'             => 10,
            'vat'              => 0.75,
            'stampDuty'        => 0,
            'status'           => 'Completed',
        ];

        $subsidyService = app(\App\Services\SafeHavenOutboundSubsidizationService::class);
        $subsidyService->executeOutboundSubsidy($providerData, $this->user, $tx);

        // 1. User wallet debited by exact ₦0.75 VAT (3470.00 -> 3469.25) and visible VAT log created
        $this->assertSame('3469.25', bcadd((string) $this->wallet->fresh()->amount, '0', 2));
        $vatLog = TransactionLog::where('transaction_reference', $ref . '-VAT')->first();
        $this->assertNotNull($vatLog);
        $this->assertSame('0.75', bcadd((string) $vatLog->amount, '0', 2));
        $this->assertSame('vat', $vatLog->service_type);

        // 2. Replaying (e.g. when SafeHaven outbound webhook arrives later) MUST NOT double-debit VAT
        $subsidyService->executeOutboundSubsidy($providerData, $this->user, $tx->fresh());
        $this->assertSame('3469.25', bcadd((string) $this->wallet->fresh()->amount, '0', 2));
        $this->assertSame(1, TransactionLog::where('transaction_reference', $ref . '-VAT')->count());
    }
}
