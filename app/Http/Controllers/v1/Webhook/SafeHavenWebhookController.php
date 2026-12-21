<?php

namespace App\Http\Controllers\v1\Webhook;

use App\Events\PushNotificationEvent;
use App\Helpers\PaymentLogger;
use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Models\Kyc;
use App\Models\PlatformFee;
use App\Models\Referral;
use App\Models\ReferralReward;
use App\Models\SafeHavenIdentityVerification;
use App\Models\SafeHavenTransaction;
use App\Models\Settings;
use App\Models\TransactionFee;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\VirtualAccount;
use App\Models\Wallet;
use App\Notifications\SafeHavenFundedWallet;
use App\Notifications\SafeHavenTransferReversed;
use App\Notifications\SafeHavenTransferSuccessful;
use App\Notifications\SafeHavenVirtualAccountDepositNotification;
use App\Notifications\SafeHavenVirtualAccountProvisionedNotification;
use App\Services\SafeHavenApiService;
use App\Services\SafeHavenFeeAbsorptionService;
use App\Services\SafeHavenOutboundSubsidizationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * SafeHaven webhook receiver.
 *
 * Design:
 *  1. Authenticate (fail closed) -> validate -> persist to the inbox table -> process -> ack.
 *  2. Once an event is durably stored we always ack with 200. Retries are driven by the inbox
 *     (reprocessStuck), NOT by the provider.
 *  3. All DB work for an event happens in ONE transaction together with the inbox status update.
 *     Any failure rolls back everything, then the failure is recorded and retried with backoff.
 *  4. External side effects (fee absorption, subsidy, notifications, push) run only AFTER commit.
 *  5. Money uses bcmath strings (scale 2), never floats. Wallets are locked with row locks.
 *
 * Requirements:
 *  - ext-bcmath
 *  - UNIQUE (provider, event_key) on webhook_inboxes
 *  - UNIQUE safe_haven_transactions.safe_haven_transaction_id
 *  - UNIQUE referral_rewards.referral_id and UNIQUE referral_rewards.transaction_id
 *  - transaction_logs.provider_response cast to array
 */
class SafeHavenWebhookController extends Controller
{
    private const PROVIDER = 'safehaven';
    private const INBOX_TABLE = 'payment_webhook_events';
    private const MAX_ATTEMPTS = 5;
    private const SCALE = 2;

    private const SETTLED_STATES = ['processed', 'needs_review', 'dead'];

    private const SUPPORTED_EVENTS = [
        'transfer',
        'virtualAccount.transfer',
        'account.credit',
        'outward.transfer',
        'transfer.outward',
        'identityCreditCheck'
    ];

    private const STATUS_MAP = [
        'Completed' => 'success',
        'Pending'   => 'pending',
        'Failed'    => 'failed',
        'Reversed'  => 'reversed',
    ];

    private const SYSTEM_REFERENCE_PREFIXES = [
        'REV-', 'VTSWEEP', 'VTREVERSE-', 'ABS-', 'SUB-', 'EXCH-', 'SMH-', 'BET_REV_', 'FLIGHT_REV_',
        // Outbound platform -> user disbursements (SafeHavenDisbursementService) and conversion sweeps.
        // The in-app wallet is already credited when these are created; the webhook must NOT credit again.
        'SHDISB-', 'FXSWEEP', 'PAYOUT-', 'FLSWEEP', 'SWP',
    ];

    /** @var array<int, array{0:string,1:callable}> side effects to run after the DB commit */
    private array $afterCommit = [];

    public function __construct(
        private SafeHavenFeeAbsorptionService $fee_absorption_service,
        private SafeHavenOutboundSubsidizationService $outbound_subsidization_service
    ) {
    }

    /* ================================================================== *
     | HTTP ENTRY POINT
     * ================================================================== */

    public function safeHavenWebhook(Request $request): Response
    {
        PaymentLogger::log('SafeHavenWebhookController@safeHavenWebhook entry', ['ip' => $request->ip()]);

        // Authenticate BEFORE reading/logging anything from the body.
        if (!self::verifySafehavenSignature($request)) {
            PaymentLogger::warning('SafeHavenWebhookController@safeHavenWebhook failed signature verification');
            return response('Unauthorized', 401);
        }

        $payload = $request->all();
        if (empty($payload)) {
            $payload = json_decode($request->getContent(), true);
        }

        $error = $this->validatePayload($payload);
        if ($error !== null) {
            PaymentLogger::warning('SafeHaven webhook rejected: ' . $error);
            return response('Invalid payload', 400);
        }

        $event = $this->eventName($payload);
        PaymentLogger::log('SafeHaven webhook received', $this->logContext($payload));

        if (!in_array($event, self::SUPPORTED_EVENTS, true)) {
            PaymentLogger::warning('SafeHaven webhook event not supported', ['event' => $event]);
            return response('Event not supported', 200);
        }

        $sanitizedPayload = $this->sanitizePayloadForStorage($payload);

        // Durable persistence. If this fails we MUST return 5xx so the provider retries.
        try {
            $eventId = $this->ingestEvent($event, $this->eventKey($sanitizedPayload), $sanitizedPayload);
            PaymentLogger::log('SafeHaven webhook ingested successfully', ['event_id' => $eventId, 'event' => $event]);
        } catch (Throwable $e) {
            PaymentLogger::error('SafeHaven webhook ingest failed', ['error' => $e->getMessage()]);
            return response('Internal server error', 500);
        }

        // Event is stored; from here on the inbox owns retries, so we always ack.
        try {
            PaymentLogger::log('SafeHavenWebhookController starting inbox processing', ['event_id' => $eventId]);
            $this->processInboxEvent($eventId);
            PaymentLogger::log('SafeHavenWebhookController finished inbox processing', ['event_id' => $eventId]);
        } catch (Throwable $e) {
            PaymentLogger::error('SafeHaven inbox processing crashed', [
                'event_id' => $eventId,
                'error'    => $e->getMessage(),
            ]);
        }

        return response('OK', 200);
    }

    public static function verifySafehavenSignature(Request $request): bool
    {
        PaymentLogger::log('SafeHavenWebhookController@verifySafehavenSignature called');
        $expected = (string) config('services.safehaven_api.webhook_secret', '');

        if ($expected === '') {
            PaymentLogger::error('SafeHaven webhook secret is not configured - rejecting all webhooks');
            return false;
        }

        $allowedIps = (array) config('services.safehaven_api.webhook_ips', []);
        if (!empty($allowedIps) && !in_array($request->ip(), $allowedIps, true)) {
            PaymentLogger::warning('SafeHaven webhook denied: IP not allowed', ['ip' => $request->ip()]);
            return false;
        }

        $received = (string) ($request->route('token') ?: $request->query('token', ''));
        if ($received === '') {
            $bodyToken = $request->input('token');
            if (!is_string($bodyToken) || $bodyToken === '') {
                $decoded = json_decode((string) $request->getContent(), true);
                $bodyToken = (is_array($decoded) && is_string($decoded['token'] ?? null)) ? $decoded['token'] : '';
            }
            $received = (string) $bodyToken;
        }

        if ($received === '' || !hash_equals($expected, $received)) {
            PaymentLogger::warning('SafeHaven webhook denied: invalid token', ['ip' => $request->ip()]);
            return false;
        }

        PaymentLogger::log('SafeHavenWebhookController@verifySafehavenSignature passed');
        return true;
    }

    /* ================================================================== *
     | PAYLOAD HELPERS
     * ================================================================== */

    private function validatePayload(mixed &$payload): ?string
    {
        PaymentLogger::log('SafeHavenWebhookController@validatePayload called');
        if (!is_array($payload) || empty($payload)) {
            return 'empty or non-array payload';
        }

        if (!isset($payload['type']) && isset($payload['eventType'])) {
            $payload['type'] = $payload['eventType'];
        }

        if (!is_string($payload['type'] ?? null) || $payload['type'] === '') {
            return 'missing event type';
        }

        $data = $payload['data'] ?? null;
        if (!is_array($data)) {
            return 'missing data object';
        }

        if (!is_scalar($data['_id'] ?? null) || (string) $data['_id'] === '') {
            return 'missing data._id';
        }

        if ($payload['type'] === 'identityCreditCheck') {
            if (!is_string($data['status'] ?? null) || trim((string) $data['status']) === '') {
                return 'missing identityCreditCheck status';
            }

            if (array_key_exists('type', $data) && $data['type'] !== null && (!is_string($data['type']) || trim($data['type']) === '')) {
                return 'invalid identityCreditCheck type';
            }

            if (array_key_exists('amount', $data) && $data['amount'] !== null && (!is_numeric($data['amount']) || (float) $data['amount'] < 0)) {
                return 'invalid amount';
            }

            if (array_key_exists('otpVerified', $data) && $data['otpVerified'] !== null && !is_bool($data['otpVerified'])) {
                return 'invalid otpVerified flag';
            }

            return null;
        }

        if (!is_numeric($data['amount'] ?? null) || (float) $data['amount'] < 0) {
            return 'invalid amount';
        }

        return null;
    }

    private function sanitizePayloadForStorage(array $payload): array
    {
        unset($payload['token']);

        if (!isset($payload['data']) || !is_array($payload['data'])) {
            return $payload;
        }

        $data = $payload['data'];

        if (!empty($data['identityNumber']) && is_scalar($data['identityNumber'])) {
            $rawNumber = (string) $data['identityNumber'];
            if (empty($data['identityNumberHash']) && !str_contains($rawNumber, '*')) {
                $data['identityNumberHash'] = SafeHavenApiService::hashIdentityNumber($rawNumber);
            }
            $data['identityNumber'] = SafeHavenApiService::maskSensitiveValue($rawNumber);
        }

        foreach (['bvn', 'nin', 'otp'] as $sensitiveField) {
            if (!empty($data[$sensitiveField]) && is_scalar($data[$sensitiveField])) {
                $data[$sensitiveField] = SafeHavenApiService::maskSensitiveValue((string) $data[$sensitiveField]);
            }
        }

        $payload['data'] = $data;
        return $payload;
    }

    private function eventName(array $payload): string
    {
        return (string) ($payload['type'] ?? $payload['eventType'] ?? '');
    }

    /**
     * Key includes status + reversal flag so that Pending -> Completed -> Reversed for the same
     * provider transaction are distinct inbox events, while true re-deliveries are deduplicated.
     */
    private function eventKey(array $payload): string
    {
        $d = $payload['data'];

        if ($this->eventName($payload) === 'identityCreditCheck') {
            $otpFlag = isset($d['otpVerified']) && is_bool($d['otpVerified'])
                ? ($d['otpVerified'] ? 'otp1' : 'otp0')
                : 'otpna';

            return sprintf(
                'identityCreditCheck:%s:%s:%s',
                $d['_id'],
                strtoupper(trim((string) ($d['status'] ?? 'na'))),
                $otpFlag
            );
        }

        return sprintf(
            '%s:%s:%s',
            $d['_id'],
            $d['status'] ?? 'na',
            ($d['isReversed'] ?? false) === true ? 'rev' : 'std'
        );
    }

    private function reference(array $payload): string
    {
        $d = $payload['data'];

        return (string) (($d['paymentReference'] ?? null) ?: ($d['sessionId'] ?? null) ?: ($d['_id'] ?? ''));
    }

    private function logContext(array $payload): array
    {
        $d = $payload['data'] ?? [];

        return [
            'event'          => $this->eventName($payload),
            'transaction_id' => $d['_id'] ?? null,
            'reference'      => $this->reference($payload),
            'status'         => $d['status'] ?? null,
            'amount'         => $d['amount'] ?? null,
        ];
    }

    private function parseDate(mixed $value, ?Carbon $default = null): ?Carbon
    {
        if (empty($value)) {
            return $default;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return $default;
        }
    }

    private function paymentChannel(array $payload): string
    {
        if ($this->eventName($payload) === 'virtualAccount.transfer') {
            return 'virtual_account';
        }

        return match ($payload['data']['providerChannel'] ?? '') {
            'NIP'      => 'bank_transfer_nip',
            'IBS'      => 'internal_transfer',
            default    => 'bank_transfer',
        };
    }

    /* ================================================================== *
     | MONEY HELPERS (bcmath strings, never floats)
     * ================================================================== */

    private function money(mixed $value): string
    {
        if (is_string($value) && preg_match('/^-?\d+(\.\d+)?$/', $value)) {
            return bcadd($value, '0', self::SCALE);
        }

        return number_format((float) $value, self::SCALE, '.', '');
    }

    private function amount(array $payload): string
    {
        return $this->money($payload['data']['amount'] ?? 0);
    }

    private function lockWallet(int $walletId): Wallet
    {
        PaymentLogger::log('SafeHavenWebhookController@lockWallet acquiring row lock', ['wallet_id' => $walletId]);
        $wallet = Wallet::query()->whereKey($walletId)->lockForUpdate()->firstOrFail();
        PaymentLogger::log('SafeHavenWebhookController@lockWallet acquired row lock successfully', ['wallet_id' => $walletId, 'current_balance' => $wallet->amount]);
        return $wallet;
    }

    /* ================================================================== *
     | RESULT HELPERS
     * ================================================================== */

    private function done(string $status = 'processed', string $message = ''): array
    {
        PaymentLogger::log('SafeHavenWebhookController@done outcome', ['status' => $status, 'message' => $message]);
        return ['status' => $status, 'message' => $message];
    }

    private function review(string $message): array
    {
        PaymentLogger::warning('SafeHaven webhook needs manual review', ['reason' => $message]);

        return ['status' => 'manual_review_required', 'message' => $message];
    }

    /* ================================================================== *
     | INBOX INFRASTRUCTURE
     * ================================================================== */

    private function ingestEvent(string $eventType, string $eventKey, array $payload): int
    {
        $payload = $this->sanitizePayloadForStorage($payload);
        PaymentLogger::log('SafeHavenWebhookController@ingestEvent starting', ['event_type' => $eventType, 'event_key' => $eventKey]);
        DB::table(self::INBOX_TABLE)->insertOrIgnore([
            'provider'   => self::PROVIDER,
            'event_key'  => $eventKey,
            'event_type' => $eventType,
            'reference'  => $this->reference($payload),
            'request_id' => $payload['data']['sessionId'] ?? null,
            'payload'    => json_encode($payload),
            'status'     => 'received',
            'attempts'   => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $id = DB::table(self::INBOX_TABLE)
            ->where('provider', self::PROVIDER)
            ->where('event_key', $eventKey)
            ->value('id');

        if (!$id) {
            PaymentLogger::error('SafeHavenWebhookController@ingestEvent row missing after insert', ['event_key' => $eventKey]);
            throw new \RuntimeException('Inbox row missing after ingest');
        }

        PaymentLogger::log('SafeHavenWebhookController@ingestEvent completed', ['event_id' => $id]);
        return (int) $id;
    }

    private function processInboxEvent(int $eventId): array
    {
        PaymentLogger::log('SafeHavenWebhookController@processInboxEvent started', ['event_id' => $eventId]);
        try {
            $outcome = DB::transaction(function () use ($eventId) {
                $this->afterCommit = [];

                $row = DB::table(self::INBOX_TABLE)->where('id', $eventId)->lockForUpdate()->first();

                if (!$row) {
                    throw new \RuntimeException("Webhook inbox row {$eventId} not found");
                }

                if (in_array($row->status, self::SETTLED_STATES, true)) {
                    PaymentLogger::log('SafeHavenWebhookController@processInboxEvent duplicate ignored (already settled)', ['event_id' => $eventId, 'status' => $row->status]);
                    return ['status' => 'duplicate_ignored', 'settled' => true];
                }

                PaymentLogger::log('SafeHavenWebhookController@processInboxEvent routing payload', ['event_id' => $eventId, 'event_type' => $row->event_type]);
                $payload = json_decode($row->payload, true);
                $result = is_array($payload)
                    ? $this->routeEvent($payload)
                    : $this->review('Stored payload is not valid JSON');

                $status = $result['status'] ?? 'processed';
                $needsReview = $status === 'manual_review_required';

                DB::table(self::INBOX_TABLE)->where('id', $eventId)->update([
                    'status'          => $needsReview ? 'needs_review' : 'processed',
                    'result'          => $status,
                    'attempts'        => DB::raw('attempts + 1'),
                    'last_error'      => $needsReview ? mb_substr((string) ($result['message'] ?? ''), 0, 500) : null,
                    'next_retry_at'   => null,
                    'last_attempt_at' => now(),
                    'processed_at'    => now(),
                    'updated_at'      => now(),
                ]);

                PaymentLogger::log('SafeHavenWebhookController@processInboxEvent transaction commit boundary reached', ['event_id' => $eventId, 'result_status' => $status]);
                return $result;
            }, 3);
        } catch (Throwable $e) {
            $this->afterCommit = [];
            PaymentLogger::error('SafeHavenWebhookController@processInboxEvent transaction failed, recording failure', ['event_id' => $eventId, 'error' => $e->getMessage()]);

            try {
                return $this->recordInboxFailure($eventId, $e);
            } catch (Throwable $inner) {
                PaymentLogger::error('Could not record inbox failure', [
                    'event_id' => $eventId,
                    'error'    => $inner->getMessage(),
                ]);

                return ['status' => 'retry_later'];
            }
        }

        if (!empty($outcome['settled'])) {
            return ['status' => 'duplicate_ignored'];
        }

        PaymentLogger::log('SafeHavenWebhookController@processInboxEvent running post-commit side effects', ['event_id' => $eventId]);
        $this->runAfterCommit($eventId);

        PaymentLogger::log('SafeHavenWebhookController@processInboxEvent finished successfully', ['event_id' => $eventId]);
        return ['status' => (string) ($outcome['status'] ?? 'processed')];
    }

    private function runAfterCommit(int $eventId): void
    {
        PaymentLogger::log('SafeHavenWebhookController@runAfterCommit started', ['event_id' => $eventId, 'jobs_count' => count($this->afterCommit)]);
        $jobs = $this->afterCommit;
        $this->afterCommit = [];

        foreach ($jobs as [$label, $job]) {
            try {
                PaymentLogger::log("SafeHavenWebhookController executing post-commit hook: {$label}", ['event_id' => $eventId]);
                $job();
                PaymentLogger::log("SafeHavenWebhookController finished post-commit hook: {$label}", ['event_id' => $eventId]);
            } catch (Throwable $e) {
                PaymentLogger::error("SafeHaven post-commit step failed: {$label}", [
                    'event_id' => $eventId,
                    'error'    => $e->getMessage(),
                ]);
            }
        }
    }

    private function recordInboxFailure(int $eventId, Throwable $e): array
    {
        PaymentLogger::log('SafeHavenWebhookController@recordInboxFailure called', ['event_id' => $eventId]);
        $attempts = (int) DB::table(self::INBOX_TABLE)->where('id', $eventId)->value('attempts') + 1;
        $dead = $attempts >= self::MAX_ATTEMPTS;

        DB::table(self::INBOX_TABLE)->where('id', $eventId)->update([
            'status'          => $dead ? 'dead' : 'failed',
            'attempts'        => $attempts,
            'last_error'      => mb_substr(get_class($e) . ': ' . $e->getMessage(), 0, 500),
            'last_attempt_at' => now(),
            'next_retry_at'   => $dead ? null : now()->addSeconds(min(30 * (2 ** $attempts), 3600)),
            'updated_at'      => now(),
        ]);

        PaymentLogger::error($dead ? 'SafeHaven webhook event DEAD' : 'SafeHaven webhook event failed, will retry', [
            'event_id' => $eventId,
            'attempts' => $attempts,
            'error'    => $e->getMessage(),
        ]);

        return ['status' => $dead ? 'dead' : 'retry_later'];
    }

    /** Run from the scheduler (withoutOverlapping) via an artisan command. */
    public function reprocessStuck(int $limit = 200): int
    {
        PaymentLogger::log('SafeHavenWebhookController@reprocessStuck started', ['limit' => $limit]);
        $ids = DB::table(self::INBOX_TABLE)
            ->where('provider', self::PROVIDER)
            ->whereIn('status', ['received', 'failed'])
            ->where(fn ($q) => $q->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now()))
            ->where('updated_at', '<', now()->subMinute())
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        foreach ($ids as $id) {
            PaymentLogger::log('SafeHavenWebhookController reprocessing stuck event', ['event_id' => $id]);
            $this->processInboxEvent((int) $id);
        }

        $stuck = DB::table(self::INBOX_TABLE)
            ->where('provider', self::PROVIDER)
            ->whereIn('status', ['needs_review', 'dead'])
            ->whereNull('alerted_at')
            ->get();

        foreach ($stuck as $row) {
            PaymentLogger::error('SafeHaven webhook needs attention', [
                'event_id'  => $row->id,
                'type'      => $row->event_type,
                'reference' => $row->reference,
                'status'    => $row->status,
                'result'    => $row->result,
                'error'     => $row->last_error,
            ]);

            DB::table(self::INBOX_TABLE)->where('id', $row->id)->update(['alerted_at' => now()]);
        }

        PaymentLogger::log('SafeHavenWebhookController@reprocessStuck finished', ['processed_count' => $ids->count()]);
        return $ids->count();
    }

    /** Admin/console only. Business-level idempotency makes replays safe. */
    public function replayEvent(int $eventId, bool $force = false): array
    {
        PaymentLogger::log('SafeHavenWebhookController@replayEvent called', ['event_id' => $eventId, 'force' => $force]);
        $allowed = $force ? ['failed', 'dead', 'needs_review', 'processed', 'received'] : ['failed', 'dead', 'needs_review'];

        $updated = DB::table(self::INBOX_TABLE)
            ->where('id', $eventId)
            ->where('provider', self::PROVIDER)
            ->whereIn('status', $allowed)
            ->update([
                'status'        => 'failed',
                'attempts'      => 0,
                'next_retry_at' => null,
                'alerted_at'    => null,
                'updated_at'    => now(),
            ]);

        if ($updated === 0) {
            PaymentLogger::warning('SafeHaven webhook event not replayable', ['event_id' => $eventId]);
            return ['status' => 'not_replayable'];
        }

        PaymentLogger::warning('SafeHaven webhook event manually replayed', ['event_id' => $eventId]);

        return $this->processInboxEvent($eventId);
    }

    /* ================================================================== *
     | ROUTING
     * ================================================================== */

    private function routeEvent(array $payload): array
    {
        PaymentLogger::log('SafeHavenWebhookController@routeEvent evaluating event');
        $event = $this->eventName($payload);
        $transferType = $payload['data']['type'] ?? null;

        PaymentLogger::log('SafeHavenWebhookController@routeEvent matched details', ['event' => $event, 'transferType' => $transferType]);

        return match (true) {
            in_array($event, ['account.credit', 'virtualAccount.transfer'], true),
                $event === 'transfer' && $transferType === 'Inwards'
            => $this->handleCredit($payload),

            in_array($event, ['outward.transfer', 'transfer.outward'], true),
                $event === 'transfer' && $transferType === 'Outwards'
            => $this->handleOutbound($payload),

            $event === 'identityCreditCheck'
            => $this->handleIdentityCreditCheck($payload),

            default => $this->review("Unroutable event '{$event}' (transfer type: " . json_encode($transferType) . ')'),
        };
    }

    /* ================================================================== *
     | IDENTITY CREDIT CHECK & VIRTUAL ACCOUNT PROVISIONING
     * ================================================================== */

    private function handleIdentityCreditCheck(array $payload): array
    {
        $d = $payload['data'] ?? [];
        $identityId = trim((string) ($d['_id'] ?? ''));
        $identityType = strtoupper(trim((string) ($d['type'] ?? 'BVN')));
        $rawStatus = trim((string) ($d['status'] ?? ''));
        $statusUpper = strtoupper($rawStatus);
        $otpVerified = $d['otpVerified'] ?? null;
        $identityNumberHash = trim((string) ($d['identityNumberHash'] ?? ''));

        PaymentLogger::log('SafeHavenWebhookController@handleIdentityCreditCheck started', [
            'identity_id'   => $identityId,
            'identity_type' => $identityType,
            'status'        => $rawStatus,
            'otp_verified'  => $otpVerified,
        ]);

        // 1. Correlate webhook with original identity verification request -> User
        $verification = SafeHavenIdentityVerification::where('identity_id', $identityId)
            ->lockForUpdate()
            ->first();

        if (!$verification && $identityNumberHash !== '') {
            $verification = SafeHavenIdentityVerification::where('identity_number_hash', $identityNumberHash)
                ->latest('id')
                ->lockForUpdate()
                ->first();
        }

        $user = $verification
            ? User::whereKey($verification->user_id)->lockForUpdate()->first()
            : null;

        if (!$user) {
            $kyc = Kyc::where('reference_id', $identityId)->first();
            if ($kyc) {
                $user = User::whereKey($kyc->user_id)->lockForUpdate()->first();
            }
        }

        if (!$user) {
            PaymentLogger::warning('SafeHavenWebhookController@handleIdentityCreditCheck unmatched customer', [
                'identity_id'   => $identityId,
                'identity_type' => $identityType,
                'status'        => $rawStatus,
            ]);
            return $this->review("Unmatched identityCreditCheck event for identity session {$identityId}");
        }

        // 2. Handle unsuccessful verification states
        if (in_array($statusUpper, ['FAILED', 'FAIL', 'REJECTED', 'CANCELLED', 'CANCELED', 'DECLINED', 'ERROR', 'EXPIRED'], true)) {
            if ($verification) {
                $verification->update([
                    'status'     => 'failed',
                    'last_error' => "Identity credit check failed with status {$rawStatus}",
                ]);
            }

            PaymentLogger::warning('SafeHavenWebhookController@handleIdentityCreditCheck verification unsuccessful', [
                'user_id'     => $user->id,
                'identity_id' => $identityId,
                'status'      => $rawStatus,
            ]);

            return $this->done('identity_check_failed', "Identity verification unsuccessful ({$rawStatus})");
        }

        // 3. Handle pending or OTP-unverified verification states
        $isSuccessStatus = in_array($statusUpper, ['SUCCESS', 'SUCCESSFUL', 'COMPLETED'], true);
        if (
            in_array($statusUpper, ['PENDING', 'PROCESSING', 'IN_PROGRESS', 'ONGOING', 'INITIATED'], true)
            || ($isSuccessStatus && $otpVerified === false)
        ) {
            if ($verification) {
                $verification->update([
                    'status'       => $otpVerified === false ? 'awaiting_otp' : 'pending',
                    'otp_verified' => ($otpVerified === true),
                ]);
            }

            PaymentLogger::log('SafeHavenWebhookController@handleIdentityCreditCheck verification pending', [
                'user_id'      => $user->id,
                'identity_id'  => $identityId,
                'status'       => $rawStatus,
                'otp_verified' => $otpVerified,
            ]);

            return $this->done('identity_check_pending', "Identity verification pending ({$rawStatus})");
        }

        // 4. Reject unrecognized statuses to manual review
        if (!$isSuccessStatus) {
            return $this->review("Unsupported identityCreditCheck status '{$rawStatus}' for session {$identityId}");
        }

        // 5. Successful verification: check if SafeHaven virtual account is already provisioned
        if ($verification) {
            $verification->update([
                'status'       => 'verified',
                'otp_verified' => ($otpVerified ?? true) === true,
            ]);
        }

        $virtualAccount = VirtualAccount::where('user_id', $user->id)
            ->where('provider', self::PROVIDER)
            ->lockForUpdate()
            ->first();

        $alreadyProvisioned = $virtualAccount && trim((string) $virtualAccount->account_number) !== '';

        // 6. Provision account via existing SafeHavenApiService::createSubAccount if missing
        if (!$alreadyProvisioned) {
            $email = trim((string) ($verification?->email_address ?: $user->email));
            $rawPhone = trim((string) ($verification?->phone_number ?: $user->phone));
            $phone = $rawPhone !== '' ? Utility::formatPhone($rawPhone) : '';
            $externalRef = trim((string) ($verification?->external_reference ?: ''));

            if ($externalRef === '') {
                $externalRef = Utility::externalReference();
                if ($verification) {
                    $verification->update(['external_reference' => $externalRef]);
                }
            }

            if ($email === '' || $phone === '' || $phone === '234') {
                PaymentLogger::error('SafeHavenWebhookController@handleIdentityCreditCheck missing user contact details for provisioning', [
                    'user_id'     => $user->id,
                    'identity_id' => $identityId,
                ]);
                return $this->review("Cannot provision SafeHaven virtual account for user {$user->id}: missing email or phone number");
            }

            PaymentLogger::log('SafeHavenWebhookController@handleIdentityCreditCheck provisioning missing SafeHaven virtual account', [
                'user_id'     => $user->id,
                'identity_id' => $identityId,
            ]);

            $apiResponse = app(SafeHavenApiService::class)->createSubAccount([
                'identityId'        => $identityId,
                'emailAddress'      => $email,
                'phoneNumber'       => $phone,
                'externalReference' => $externalRef,
                'identity_type'     => $identityType,
            ], $user, []);

            // Re-query DB to confirm account was actually persisted with a valid account number
            $virtualAccount = VirtualAccount::where('user_id', $user->id)
                ->where('provider', self::PROVIDER)
                ->lockForUpdate()
                ->first();

            if (
                !$apiResponse
                || isset($apiResponse['error'])
                || !$virtualAccount
                || trim((string) $virtualAccount->account_number) === ''
            ) {
                PaymentLogger::error('SafeHavenWebhookController@handleIdentityCreditCheck virtual account provisioning failed', [
                    'user_id'     => $user->id,
                    'identity_id' => $identityId,
                ]);
                throw new \RuntimeException("SafeHaven virtual account provisioning failed for user {$user->id} and session {$identityId}");
            }
        }

        // 7. Confirm persisted account and send email once (after commit)
        if ($verification) {
            $verification->update([
                'status'                 => 'provisioned',
                'otp_verified'           => true,
                'account_provisioned_at' => $verification->account_provisioned_at ?? now(),
                'last_error'             => null,
            ]);
        }

        $emailAlreadySent = ($virtualAccount->account_ready_email_sent_at !== null)
            || ($verification && $verification->account_email_sent_at !== null);

        if (!$emailAlreadySent) {
            $sentAt = now();
            $virtualAccount->update(['account_ready_email_sent_at' => $sentAt]);
            if ($verification) {
                $verification->update(['account_email_sent_at' => $sentAt]);
            }

            $userId = (int) $user->id;
            $virtualAccountId = (int) $virtualAccount->id;

            $this->afterCommit[] = ['notification:virtual_account_ready', function () use ($userId, $virtualAccountId) {
                $freshUser = User::find($userId);
                $freshAccount = VirtualAccount::find($virtualAccountId);

                if ($freshUser && $freshAccount && trim((string) $freshAccount->account_number) !== '') {
                    $freshUser->notify(new SafeHavenVirtualAccountProvisionedNotification($freshAccount));
                }
            }];
        }

        PaymentLogger::log('SafeHavenWebhookController@handleIdentityCreditCheck completed', [
            'user_id'             => $user->id,
            'identity_id'         => $identityId,
            'already_provisioned' => $alreadyProvisioned,
            'email_queued'        => !$emailAlreadySent,
        ]);

        return $this->done(
            $alreadyProvisioned ? 'processed_existing_account' : 'processed_account_provisioned',
            $alreadyProvisioned
                ? 'Identity verified and existing SafeHaven virtual account confirmed'
                : 'Identity verified and SafeHaven virtual account provisioned'
        );
    }

    private function systemAccounts(): array
    {
        return array_values(array_filter(array_map('strval', [
            Settings::get('safehaven_revenue_account'),
            Settings::get('safehaven_referral_account'),
            Settings::get('safehaven_sweep_account'),
            Settings::get('safehaven_fee_absorption_account'),
            config('services.safehaven_api.default_account'),
        ])));
    }

    private function hasSystemPrefix(string $reference): bool
    {
        foreach (self::SYSTEM_REFERENCE_PREFIXES as $prefix) {
            if (str_starts_with($reference, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /* ================================================================== *
     | INBOUND CREDITS
     * ================================================================== */

    private function handleCredit(array $payload): array
    {
        PaymentLogger::log('SafeHavenWebhookController@handleCredit started', $this->logContext($payload));
        $d = $payload['data'];
        $creditAccount = (string) ($d['creditAccountNumber'] ?? '');
        $revenueAccount = Settings::get('safehaven_revenue_account') ?? Settings::get('safehaven_sweep_account');

        if ($creditAccount !== '' && $creditAccount === (string) $revenueAccount) {
            PaymentLogger::log('Revenue account credited', $this->logContext($payload));
            return $this->done('revenue_credit_acknowledged');
        }

        $virtualAccount = VirtualAccount::with('user.wallet')->where('account_number', $creditAccount)->first();

        if (!$virtualAccount) {
            PaymentLogger::warning('Unmapped credit webhook received', $this->logContext($payload));
            return $this->done('ignored_unmapped_credit');
        }

        if (!$virtualAccount->user || !$virtualAccount->user->wallet) {
            PaymentLogger::error('Virtual account has no user/wallet mapping', ['credit_account' => $creditAccount]);
            return $this->review("Virtual account {$creditAccount} has no user/wallet");
        }

        $status = (string) ($d['status'] ?? '');

        if ($status === 'Reversed' || ($d['isReversed'] ?? false) === true) {
            PaymentLogger::log('SafeHavenWebhookController@handleCredit routing to reversal', $this->logContext($payload));
            return $this->handleReversal($payload);
        }

        if ($status !== 'Completed') {
            PaymentLogger::log('SafeHavenWebhookController@handleCredit ignoring non-completed status', ['status' => $status]);
            return $this->done('ignored_not_completed');
        }

        $reference = $this->reference($payload);

        // Any credit whose money originates from one of OUR accounts (revenue / sweep / fee-absorption /
        // master pool) is an internal movement: the customer's in-app wallet is credited by the app itself
        // (e.g. USDT->NGN conversion), so crediting again here would double-pay the user.
        $debitAccount = (string) ($d['debitAccountNumber'] ?? '');
        if ($debitAccount !== '' && in_array($debitAccount, $this->systemAccounts(), true)) {
            PaymentLogger::log('SafeHavenWebhookController@handleCredit ignoring credit originating from a platform account', [
                'reference'     => $reference,
                'debit_account' => $debitAccount,
            ]);
            return $this->done('ignored_internal_credit');
        }

        // Internal P2P transfer between two users' SafeHaven sub-accounts (P2P- prefix).
        // Verify against our DB wallet_transfer_out log so external senders cannot spoof P2P-,
        // prevent double-crediting if already settled synchronously, or finalize if it was left in 'processing'.
        if (str_starts_with($reference, 'P2P-')) {
            $p2pDebit = TransactionLog::where('transaction_reference', $reference)
                ->where('category', 'wallet_transfer_out')
                ->lockForUpdate()
                ->first();

            $p2pPayload = is_array($p2pDebit?->payload)
                ? $p2pDebit->payload
                : (json_decode((string) ($p2pDebit?->payload ?? ''), true) ?? []);

            $matchesAccounts = $p2pDebit
                && ($p2pPayload['sender_account'] ?? '') === $debitAccount
                && ($p2pPayload['recipient_account'] ?? '') === $creditAccount;

            if (!$matchesAccounts) {
                PaymentLogger::warning('Reserved P2P reference prefix did not match an internal transfer', [
                    'reference'      => $reference,
                    'debit_account'  => $debitAccount,
                    'credit_account' => $creditAccount,
                ]);
                return $this->review('Reserved P2P reference prefix did not match an internal transfer');
            }

            if ($p2pDebit->status === 'processing') {
                $amountStr       = bcadd((string) $p2pDebit->amount, '0', self::SCALE);
                $recipientWallet = $this->lockWallet((int) $virtualAccount->user->wallet->id);
                $recipientBefore = bcadd((string) $recipientWallet->amount, '0', self::SCALE);
                $recipientAfter  = bcadd($recipientBefore, $amountStr, self::SCALE);

                $recipientWallet->amount = $recipientAfter;
                $recipientWallet->save();

                $p2pDebit->update([
                    'status'            => 'successful',
                    'paid_at'           => now(),
                    'provider_response' => $payload,
                ]);

                if (!TransactionLog::where('transaction_reference', $reference . '-IN')->exists()) {
                    TransactionLog::create([
                        'user_id'               => $virtualAccount->user->id,
                        'wallet_id'             => $recipientWallet->id,
                        'type'                  => 'credit',
                        'category'              => 'wallet_transfer_in',
                        'service_type'          => 'in_app_transfer',
                        'amount'                => $amountStr,
                        'charges'               => '0.00',
                        'amount_before'         => $recipientBefore,
                        'amount_after'          => $recipientAfter,
                        'transaction_reference' => $reference . '-IN',
                        'status'                => 'successful',
                        'provider'              => self::PROVIDER,
                        'channel'               => 'internal',
                        'currency'              => 'NGN',
                        'fee_sweep_status'      => 'skipped_no_fee',
                        'paid_at'               => now(),
                        'description'           => 'Received In-App Transfer',
                        'payload'               => array_merge($p2pPayload, ['settled_via' => 'safehaven_webhook']),
                        'provider_response'     => $payload,
                    ]);
                }

                $this->afterCommit[] = [
                    'invalidate P2P recipient snapshot cache',
                    fn () => \App\Services\SafeHavenSettlementService::invalidateAccountSnapshotFromVirtualAccount($virtualAccount),
                ];

                $senderUser = $p2pDebit->user;
                if ($senderUser) {
                    $this->afterCommit[] = [
                        'invalidate P2P sender snapshot cache',
                        fn () => \App\Services\SafeHavenSettlementService::invalidateAccountSnapshotForUser($senderUser),
                    ];
                }

                PaymentLogger::log('SafeHavenWebhookController@handleCredit finalized processing P2P transfer', [
                    'reference' => $reference,
                ]);
                return $this->done('processed_p2p_finalized');
            }

            PaymentLogger::log('SafeHavenWebhookController@handleCredit ignoring already-settled internal P2P credit', [
                'reference' => $reference,
                'status'    => $p2pDebit->status,
            ]);
            return $this->done('ignored_internal_p2p_credit');
        }

        if ($this->hasSystemPrefix($reference)) {
            // Internal refunds/subsidies must never credit a customer wallet. But the reference is
            // sender-controlled, so only trust it when the money really came from one of our accounts.
            if (in_array((string) ($d['debitAccountNumber'] ?? ''), $this->systemAccounts(), true)) {
                PaymentLogger::log('SafeHavenWebhookController@handleCredit ignoring internal credit', ['reference' => $reference]);
                return $this->done('ignored_internal_credit');
            }

            PaymentLogger::warning('Reserved internal reference prefix used by non-system sender', ['reference' => $reference]);
            return $this->review('Reserved internal reference prefix used by a non-system sender');
        }

        if (stripos((string) ($d['narration'] ?? ''), 'Balance Migra') !== false) {
            PaymentLogger::warning('Balance migration credit skipped', $this->logContext($payload));
            return $this->done('ignored_balance_migration');
        }

        // Primary idempotency guard: the provider's own transaction id.
        if (SafeHavenTransaction::where('safe_haven_transaction_id', (string) $d['_id'])->exists()) {
            PaymentLogger::log('SafeHavenWebhookController@handleCredit duplicate transaction ignored', ['safe_haven_transaction_id' => $d['_id']]);
            return $this->done('duplicate_ignored');
        }

        PaymentLogger::log('SafeHavenWebhookController@handleCredit proceeding to credit virtual account', $this->logContext($payload));
        return $this->creditVirtualAccount($payload, $virtualAccount);
    }

    private function creditVirtualAccount(array $payload, VirtualAccount $virtualAccount): array
    {
        PaymentLogger::log('SafeHavenWebhookController@creditVirtualAccount started', ['virtual_account_id' => $virtualAccount->id]);
        $d = $payload['data'];
        $user = $virtualAccount->user;
        $transactionId = (string) $d['_id'];
        $amount = $this->amount($payload);

        if (bccomp($amount, '0', self::SCALE) <= 0) {
            PaymentLogger::warning('Completed credit with non-positive amount', ['amount' => $amount]);
            return $this->review('Completed credit with non-positive amount');
        }

        // Lock the wallet row; every balance number below is derived from the locked row.
        $wallet = $this->lockWallet((int) $user->wallet->id);

        $reference = $this->depositReference($this->reference($payload), $transactionId);
        $fee = $this->calculateFee('deposit', $amount);

        $before = $this->money($wallet->amount);
        $afterCredit = bcadd($before, $amount, self::SCALE);
        $final = bcsub($afterCredit, $fee['fee'], self::SCALE);
        $tier = $this->evaluateTier($user, $final);

        PaymentLogger::log('SafeHavenWebhookController@creditVirtualAccount creating transaction log', ['user_id' => $user->id, 'amount' => $amount]);
        $transaction = TransactionLog::create([
            'user_id'               => $user->id,
            'wallet_id'             => $wallet->id,
            'amount'                => $amount,
            'amount_before'         => $before,
            'amount_after'          => $afterCredit,
            'currency'              => 'NGN',
            'description'           => 'Received from ' . ($d['debitAccountName'] ?? 'External source'),
            'status'                => 'successful',
            'type'                  => 'credit',
            'category'              => 'external_bank_deposit',
            'service_type'          => 'external_bank_deposit',
            'purpose'               => 'wallet_funding',
            'payable_type'          => Wallet::class,
            'payable_id'            => $wallet->id,
            'provider'              => self::PROVIDER,
            'image'                 => null,
            'transaction_reference' => $reference,
            'channel'               => $this->paymentChannel($payload),
            'paid_at'               => $this->parseDate($d['createdAt'] ?? null, now()),
            'provider_response'     => ['data' => $payload, 'tier_check_result' => $tier],
        ]);

        $this->upsertSafeHavenTransaction($transaction, $payload, 'success');

        if (bccomp($fee['fee'], '0', self::SCALE) > 0) {
            PaymentLogger::log('SafeHavenWebhookController@creditVirtualAccount recording fee', ['fee' => $fee['fee']]);
            $this->recordFee($transaction, $wallet, $fee, $afterCredit, $final);
        }

        $wallet->amount = $final;
        if ($tier['exceeded']) {
            $wallet->status = 'locked';
            $wallet->has_exceeded_limit = true;
            PaymentLogger::warning('Wallet locked: tier limit exceeded', [
                'user_id' => $user->id,
                'limit'   => $tier['limit'],
                'balance' => $final,
            ]);
        }
        $wallet->save();
        PaymentLogger::log('SafeHavenWebhookController@creditVirtualAccount wallet saved successfully', ['wallet_id' => $wallet->id, 'new_balance' => $final]);

        // Invalidate cached SafeHaven balance snapshot so subsequent debits see the new deposit immediately
        $vaRaw = $virtualAccount->raw_response ?? null;
        if (is_string($vaRaw) && $vaRaw !== '') {
            $vaRaw = json_decode($vaRaw, true);
            if (is_string($vaRaw) && $vaRaw !== '') {
                $vaRaw = json_decode($vaRaw, true);
            }
        }
        $vaProviderId = is_array($vaRaw) ? trim((string) ($vaRaw['_id'] ?? '')) : '';
        if ($vaProviderId !== '') {
            $this->afterCommit[] = ['invalidate snapshot cache', fn () => \Illuminate\Support\Facades\Cache::forget("safehaven:account_snapshot:{$vaProviderId}")];
        }

        if (filter_var(Settings::get('referral_status', 'inactive'), FILTER_VALIDATE_BOOLEAN)
            || Settings::get('referral_status', 'inactive') === 'active') {
            PaymentLogger::log('SafeHavenWebhookController@creditVirtualAccount checking referral reward', ['user_id' => $user->id]);
            $this->processReferralReward($user, $transaction, $amount);
        }

        if ($this->planFeeAbsorption($transaction)) {
            $transactionId = $transaction->id;
            PaymentLogger::log('SafeHavenWebhookController@creditVirtualAccount planning post-commit fee absorption', ['transaction_id' => $transactionId]);
            $this->afterCommit[] = ['fee absorption', fn () => $this->runFeeAbsorption($transactionId)];
        }

        $sender = $d['debitAccountName'] ?? 'Someone';
        $this->queueNotification($user, 'virtual_account_funding_completed', $transaction, $payload);
        $this->queuePush($user, 'Transaction Notification', "{$sender} just sent you ₦" . number_format((float) $amount, 2));

        PaymentLogger::log('Virtual account funded', [
            'transaction_log_id' => $transaction->id,
            'user_id'            => $user->id,
            'amount'             => $amount,
            'fee'                => $fee['fee'],
            'tier'               => $tier,
        ]);

        return $this->done('processed', 'Virtual account funded');
    }

    /** Sender-controlled references can collide with existing ones; never let that drop a deposit. */
    private function depositReference(string $reference, string $transactionId): string
    {
        if (!TransactionLog::where('transaction_reference', $reference)->exists()) {
            return $reference;
        }

        return $reference . '-' . $transactionId;
    }

    /* ================================================================== *
     | OUTBOUND TRANSFERS
     * ================================================================== */

    private function handleOutbound(array $payload): array
    {
        PaymentLogger::log('SafeHavenWebhookController@handleOutbound started', $this->logContext($payload));
        $d = $payload['data'];
        $reference = $this->reference($payload);

        if ($this->hasSystemPrefix($reference) || str_starts_with($reference, 'P2P-')) {
            PaymentLogger::log('SafeHavenWebhookController@handleOutbound ignoring internal debit', ['reference' => $reference]);
            return $this->done('ignored_internal_debit');
        }

        $status = (string) ($d['status'] ?? '');

        if (in_array($status, ['Reversed', 'Failed'], true) || ($d['isReversed'] ?? false) === true) {
            PaymentLogger::log('SafeHavenWebhookController@handleOutbound routing to reversal', $this->logContext($payload));
            return $this->handleReversal($payload);
        }

        if ($status !== 'Completed') {
            PaymentLogger::log('SafeHavenWebhookController@handleOutbound ignoring non-completed status', ['status' => $status]);
            return $this->done('ignored_not_completed');
        }

        $transaction = TransactionLog::where('transaction_reference', $reference)
            ->where('provider', self::PROVIDER)
            ->lockForUpdate()
            ->first();

        if (!$transaction) {
            // Webhook can beat our own insert. Throw => rollback => retry with backoff => dead + alert.
            PaymentLogger::error('Outbound transaction log not found for reference', ['reference' => $reference]);
            throw new \RuntimeException("Outbound transaction log not found for reference {$reference}");
        }

        if (in_array($transaction->status, ['reversed', 'failed'], true)) {
            PaymentLogger::warning('Completed webhook received for already failed/reversed transaction', [
                'transaction_id' => $transaction->id,
                'status'         => $transaction->status,
            ]);
            return $this->review("Completed webhook received for a transaction already {$transaction->status}");
        }

        // Handle transfers already marked successful synchronously (or replayed after a post-commit crash)
        if (in_array($transaction->status, ['successful', 'success'], true)) {
            $autoSweep = filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);
            $preferredProvider = strtolower(trim((string) Settings::get('preferred_provider', '')));
            $subsidySettled = in_array(
                $transaction->subsidy_status,
                ['completed', 'skipped_no_subsidy', 'handled_by_auto_sweep', 'processing'],
                true
            );

            $chargesStr = $this->money($transaction->charges ?? '0');
            $feeSweepSettled = in_array(
                $transaction->fee_sweep_status,
                ['completed', 'skipped_no_fee', 'handled_by_auto_sweep', 'processing', 'skipped_provider'],
                true
            );
            $needsFeeSweep = ($preferredProvider === 'safehaven' && !$autoSweep && !$feeSweepSettled && bccomp($chargesStr, '0.00', self::SCALE) > 0);
            $needsSubsidy = ($preferredProvider === 'safehaven' && !$autoSweep && !$subsidySettled);

            if ($needsSubsidy || $needsFeeSweep) {
                // Ensure SafeHaven fees/VAT/stamp_duty are recorded on safe_haven_transactions
                $this->upsertSafeHavenTransaction($transaction, $payload, 'success');

                $user = $transaction->user;
                if (!$user) {
                    PaymentLogger::error('SafeHavenWebhookController@handleOutbound missing user for settlement dispatch', [
                        'transaction_id' => $transaction->id,
                    ]);
                    return $this->review("Outbound transaction {$transaction->id} has no linked user for settlement.");
                }

                if ($needsSubsidy) {
                    PaymentLogger::log('SafeHavenWebhookController@handleOutbound queueing subsidy for already-successful transfer', [
                        'transaction_id' => $transaction->id,
                        'subsidy_status' => $transaction->subsidy_status,
                    ]);

                    $this->afterCommit[] = [
                        'outbound subsidy',
                        fn () => $this->outbound_subsidization_service->executeOutboundSubsidy($d, $user, $transaction),
                    ];
                }

                if ($needsFeeSweep) {
                    $debitAcc = $d['debitAccountNumber'] ?? null;
                    $this->afterCommit[] = [
                        'outbound platform fee sweep',
                        fn () => app(\App\Services\SafeHavenRevenueSweepService::class)->executeTransfer(
                            fee: $chargesStr,
                            data: [
                                'service_type'       => $transaction->category ?? 'transfer',
                                'sub_account_number' => $debitAcc,
                                'reference_prefix'   => 'SWP',
                                'narration'          => "Platform Fee Deduction - Txn #{$reference}",
                            ],
                            user: $user,
                            transaction: $transaction
                        ),
                    ];
                }

                $this->afterCommit[] = [
                    'invalidate outbound sender snapshot cache',
                    fn () => \App\Services\SafeHavenSettlementService::invalidateAccountSnapshotForUser($user),
                ];

                return $this->done('processed_subsidy_only', 'Outbound settlement dispatched for completed transfer');
            }

            PaymentLogger::log('SafeHavenWebhookController@handleOutbound duplicate ignored', [
                'transaction_id' => $transaction->id,
                'subsidy_status' => $transaction->subsidy_status,
            ]);
            return $this->done('duplicate_ignored');
        }

        PaymentLogger::log('SafeHavenWebhookController@handleOutbound updating transaction status to successful', [
            'transaction_id' => $transaction->id,
        ]);

        $transaction->update([
            'status'            => 'successful',
            'paid_at'           => $this->parseDate($d['approvedAt'] ?? null) ?? $this->parseDate($d['createdAt'] ?? null, now()),
            'provider_response' => $payload,
        ]);

        $this->upsertSafeHavenTransaction($transaction, $payload, 'success');

        $user = $transaction->user;
        $amount = $this->amount($payload);
        $recipient = $d['creditAccountName'] ?? 'recipient';
        $autoSweep = filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);
        $preferredProvider = strtolower(trim((string) Settings::get('preferred_provider', '')));
        $chargesStr = $this->money($transaction->charges ?? '0');

        if ($user) {
            // The subsidy service performs external money movement: it must run after commit and is
            // guarded atomically on `subsidy_status`.
            PaymentLogger::log('SafeHavenWebhookController@handleOutbound queueing outbound subsidy after commit', [
                'transaction_id' => $transaction->id,
            ]);

            $this->afterCommit[] = [
                'outbound subsidy',
                fn () => $this->outbound_subsidization_service->executeOutboundSubsidy($d, $user, $transaction),
            ];

            // Sweep platform fee to safehaven_revenue_account when resolving a processing outbound transfer
            if (
                $preferredProvider === 'safehaven' &&
                !$autoSweep &&
                bccomp($chargesStr, '0.00', self::SCALE) > 0 &&
                !in_array($transaction->fee_sweep_status, ['completed', 'processing', 'skipped_no_fee', 'handled_by_auto_sweep'], true)
            ) {
                $debitAcc = $d['debitAccountNumber'] ?? null;
                $this->afterCommit[] = [
                    'outbound platform fee sweep',
                    fn () => app(\App\Services\SafeHavenRevenueSweepService::class)->executeTransfer(
                        fee: $chargesStr,
                        data: [
                            'service_type'       => $transaction->category ?? 'transfer',
                            'sub_account_number' => $debitAcc,
                            'reference_prefix'   => 'SWP',
                            'narration'          => "Platform Fee Deduction - Txn #{$reference}",
                        ],
                        user: $user,
                        transaction: $transaction
                    ),
                ];
            }

            $this->afterCommit[] = [
                'invalidate outbound sender snapshot cache',
                fn () => \App\Services\SafeHavenSettlementService::invalidateAccountSnapshotForUser($user),
            ];
        } else {
            PaymentLogger::error('SafeHavenWebhookController@handleOutbound missing user for subsidy dispatch', [
                'transaction_id' => $transaction->id,
            ]);
        }

        $this->queueNotification($user, 'external_bank_transfer_completed', $transaction, $payload);
        $this->queuePush($user, 'Debit Notification', '₦' . number_format((float) $amount, 2) . " successfully sent to {$recipient}");

        PaymentLogger::log('SafeHavenWebhookController@handleOutbound completed successfully', [
            'transaction_id' => $transaction->id,
        ]);

        return $this->done('processed', 'Outbound transfer completed');
    }

    /* ================================================================== *
     | REVERSALS
     * ================================================================== */

    private function handleReversal(array $payload): array
    {
        PaymentLogger::log('SafeHavenWebhookController@handleReversal started', $this->logContext($payload));
        $d = $payload['data'];
        $original = $this->findOriginalTransaction($payload);

        if (!$original) {
            // Out-of-order delivery: retry until the original exists.
            PaymentLogger::error('Original transaction not found for reversal', ['reference' => $this->reference($payload)]);
            throw new \RuntimeException('Original transaction not found for reversal ' . $this->reference($payload));
        }

        if ($original->status === 'reversed') {
            PaymentLogger::log('SafeHavenWebhookController@handleReversal duplicate ignored (already reversed)', ['original_transaction_id' => $original->id]);
            return $this->done('duplicate_ignored');
        }

        if ($original->status === 'failed') {
            PaymentLogger::warning('Reversal received for already failed transaction', ['original_transaction_id' => $original->id]);
            return $this->review('Reversal received for a transaction already marked failed');
        }

        if (!$original->wallet_id) {
            PaymentLogger::error('Original transaction has no wallet', ['original_transaction_id' => $original->id]);
            return $this->review('Original transaction has no wallet');
        }

        // Always use OUR recorded amount (plus charges on debit reversals), never the reversal payload amount.
        $principalAmount = $this->money($original->amount);
        $chargesAmount = $this->money($original->charges ?? '0');
        $amount = ($original->type === 'debit')
            ? bcadd($principalAmount, $chargesAmount, self::SCALE)
            : $principalAmount;
        $wasFeeSwept = ($original->type === 'debit' && $original->fee_sweep_status === 'completed' && bccomp($chargesAmount, '0.00', self::SCALE) > 0);
        $wallet = $this->lockWallet((int) $original->wallet_id);
        $before = $this->money($wallet->amount);

        if ($original->type === 'debit') {
            $after = bcadd($before, $amount, self::SCALE);
            $serviceType = 'transfer_reversed';
            $refundType = 'credit';
            PaymentLogger::log('SafeHavenWebhookController@handleReversal calculated debit reversal refund', [
                'principal' => $principalAmount,
                'charges'   => $chargesAmount,
                'total'     => $amount,
                'before'    => $before,
                'after'     => $after,
            ]);
        } elseif ($original->type === 'credit') {
            if (bccomp($before, $amount, self::SCALE) < 0) {
                // Do not mutate anything: a human must decide how to recover the shortfall.
                PaymentLogger::error('Deposit clawback exceeds wallet balance', ['balance' => $before, 'amount' => $amount, 'wallet_id' => $wallet->id]);
                return $this->review("Deposit clawback of {$amount} exceeds wallet balance {$before} (transaction {$original->id})");
            }
            $after = bcsub($before, $amount, self::SCALE);
            $serviceType = 'payment_reversal';
            $refundType = 'debit';
            PaymentLogger::log('SafeHavenWebhookController@handleReversal calculated credit reversal clawback', ['amount' => $amount, 'before' => $before, 'after' => $after]);
        } else {
            PaymentLogger::error('Unsupported original transaction type', ['type' => $original->type]);
            return $this->review("Unsupported original transaction type '{$original->type}'");
        }

        $wallet->amount = $after;
        $wallet->save();
        PaymentLogger::log('SafeHavenWebhookController@handleReversal wallet balance updated successfully', ['wallet_id' => $wallet->id, 'new_balance' => $after]);

        $originalUpdates = [
            'status'            => 'reversed',
            'provider_response' => ['reversal' => $payload, 'previous' => $original->provider_response],
            'reason'            => $d['responseMessage'] ?? $d['reversalReference'] ?? 'Payment reversed',
        ];
        if ($original->fee_sweep_status === null) {
            $originalUpdates['fee_sweep_status'] = 'skipped_failed';
        }
        $original->update($originalUpdates);

        SafeHavenTransaction::where('transaction_log_id', $original->id)->update([
            'status'             => 'reversed',
            'is_reversed'        => true,
            'reversal_reference' => $d['reversalReference'] ?? null,
        ]);

        $this->recordRefundTransaction($original, $wallet, $serviceType, $refundType, $amount, $before, $after);

        $user = $original->user;
        if ($wasFeeSwept) {
            $freshOriginal = $original->fresh();
            $this->afterCommit[] = [
                'reverse swept platform fee',
                fn () => app(\App\Services\SafeHavenVtPassReversalService::class)->reverseSweep($freshOriginal, $chargesAmount),
            ];
        }
        if ($user) {
            $this->afterCommit[] = [
                'invalidate reversal user snapshot cache',
                fn () => \App\Services\SafeHavenSettlementService::invalidateAccountSnapshotForUser($user),
            ];
        }
        $this->queueNotification($user, 'payment_reversed', $original, $payload);

        if ($refundType === 'credit') {
            $this->queuePush($user, 'Transfer Failed & Refunded', 'Your transfer of ₦' . number_format((float) $amount, 2) . ' failed and has been refunded to your wallet.');
        } else {
            $this->queuePush($user, 'Deposit Reversed', 'A deposit of ₦' . number_format((float) $amount, 2) . ' was reversed by the sender\'s bank.');
        }

        PaymentLogger::log('Reversal processed', [
            'transaction_log_id' => $original->id,
            'amount'             => $amount,
            'direction'          => $refundType,
            'balance_before'     => $before,
            'balance_after'      => $after,
        ]);

        return $this->done('processed', 'Reversal processed');
    }

    private function findOriginalTransaction(array $payload): ?TransactionLog
    {
        PaymentLogger::log('SafeHavenWebhookController@findOriginalTransaction looking up original transaction');
        $transactionId = (string) $payload['data']['_id'];
        $reference = $this->reference($payload);

        $safeHaven = SafeHavenTransaction::query()
            ->where(fn ($q) => $q->where('safe_haven_transaction_id', $transactionId)->orWhere('payment_reference', $reference))
            ->first();

        $base = TransactionLog::query()->where('provider', self::PROVIDER)->lockForUpdate();

        if ($safeHaven && $safeHaven->transaction_log_id) {
            $found = (clone $base)->whereKey($safeHaven->transaction_log_id)->first();
            if ($found) {
                PaymentLogger::log('SafeHavenWebhookController@findOriginalTransaction found via SafeHavenTransaction map', ['transaction_log_id' => $found->id]);
                return $found;
            }
        }

        $foundByRef = $base->where('transaction_reference', $reference)->first();
        if ($foundByRef) {
            PaymentLogger::log('SafeHavenWebhookController@findOriginalTransaction found via reference match', ['transaction_log_id' => $foundByRef->id]);
        }
        return $foundByRef;
    }

    private function recordRefundTransaction(
        TransactionLog $original,
        Wallet $wallet,
        string $serviceType,
        string $type,
        string $amount,
        string $before,
        string $after
    ): void {
        PaymentLogger::log('SafeHavenWebhookController@recordRefundTransaction creating refund transaction log', ['original_transaction_id' => $original->id]);
        TransactionLog::create([
            'user_id'               => $original->user_id,
            'wallet_id'             => $wallet->id,
            'type'                  => $type,
            'amount'                => $amount,
            'category'              => 'refund',
            'transaction_reference' => Utility::txRef('reverse', 'system'),
            'service_type'          => $serviceType,
            'amount_before'         => $before,
            'amount_after'          => $after,
            'status'                => 'successful',
            'provider'              => self::PROVIDER,
            'channel'               => 'internal',
            'currency'              => 'NGN',
            'fee_sweep_status'      => 'skipped_no_fee',
            'description'           => $serviceType === 'payment_reversal' ? 'reversed payment clawback' : 'reversed transfer refund',
            'payload'               => [
                'source'                  => 'webhook_refund',
                'original_transaction_id' => $original->id,
                'provider'                => self::PROVIDER,
                'channel'                 => 'internal',
            ],
        ]);
        PaymentLogger::log('SafeHavenWebhookController@recordRefundTransaction completed', ['original_transaction_id' => $original->id]);
    }

    /* ================================================================== *
     | SAFEHAVEN TRANSACTION RECORD
     * ================================================================== */

    private function upsertSafeHavenTransaction(TransactionLog $transaction, array $payload, ?string $status = null): SafeHavenTransaction
    {
        PaymentLogger::log('SafeHavenWebhookController@upsertSafeHavenTransaction started', ['transaction_id' => $transaction->id]);
        $d = $payload['data'];

        $record = SafeHavenTransaction::firstOrNew(['safe_haven_transaction_id' => (string) $d['_id']]);

        $attributes = [
            'transaction_log_id'     => $transaction->id,
            'user_id'                => $transaction->user_id,
            'session_id'             => $d['sessionId'] ?? null,
            'payment_reference'      => $d['paymentReference'] ?? null,
            'reference'              => $d['paymentReference'] ?? null,
            'name_enquiry_reference' => $d['nameEnquiryReference'] ?? null,
            'virtual_account_id'     => $d['virtualAccount'] ?? null,
            'amount'                 => $this->amount($payload),
            'fees'                   => $d['fees'] ?? 0,
            'vat'                    => $d['vat'] ?? 0,
            'stamp_duty'             => $d['stampDuty'] ?? 0,
            'currency'               => 'NGN',
            'transfer_type'          => $d['type'] ?? null,
            'provider'               => $d['provider'] ?? null,
            'provider_channel'       => $d['providerChannel'] ?? null,
            'credit_account_name'    => $d['creditAccountName'] ?? null,
            'credit_account_number'  => $d['creditAccountNumber'] ?? null,
            'debit_account_name'     => $d['debitAccountName'] ?? null,
            'debit_account_number'   => $d['debitAccountNumber'] ?? null,
            'narration'              => $d['narration'] ?? null,
            'response_code'          => $d['responseCode'] ?? null,
            'response_message'       => $d['responseMessage'] ?? null,
            'status'                 => $status ?? (self::STATUS_MAP[$d['status'] ?? ''] ?? 'pending'),
            'is_reversed'            => $d['isReversed'] ?? false,
            'reversal_reference'     => $d['reversalReference'] ?? null,
            'webhook_type'           => $this->eventName($payload),
            'metadata'               => json_encode($payload),
            'approved_at'            => $this->parseDate($d['approvedAt'] ?? null),
        ];

        if (!$record->exists) {
            $attributes['created_at'] = $this->parseDate($d['createdAt'] ?? null, now());
        }

        $record->forceFill($attributes)->save();
        PaymentLogger::log('SafeHavenWebhookController@upsertSafeHavenTransaction completed', ['safe_haven_transaction_id' => $d['_id']]);

        return $record;
    }

    /* ================================================================== *
     | FEES & TIERS
     * ================================================================== */

    private function calculateFee(string $type, string $amount): array
    {
        PaymentLogger::log('SafeHavenWebhookController@calculateFee looking up fee rule', ['type' => $type, 'amount' => $amount]);
        // No try/catch on purpose: a DB error must fail the event and retry, not silently waive the fee.
        $rule = TransactionFee::where('provider', self::PROVIDER)
            ->where('type', $type)
            ->where('min', '<=', $amount)
            ->where('max', '>=', $amount)
            ->first();

        if (!$rule) {
            PaymentLogger::log('SafeHavenWebhookController@calculateFee no matching fee rule found, zero fee applied', ['type' => $type]);
            return ['fee' => '0.00', 'fee_percentage' => '0', 'fee_rule_id' => null];
        }

        $fee = $this->money($rule->fee);

        // Never charge more than the deposit itself.
        if (bccomp($fee, $amount, self::SCALE) > 0) {
            $fee = $amount;
        }

        $percentage = bccomp($amount, '0', self::SCALE) > 0
            ? bcmul(bcdiv($fee, $amount, 6), '100', 4)
            : '0';

        PaymentLogger::log('SafeHavenWebhookController@calculateFee fee calculated', ['fee' => $fee, 'fee_rule_id' => $rule->id]);
        return [
            'fee'            => $fee,
            'fee_percentage' => $percentage,
            'fee_rule_id'    => $rule->id,
            'amount_range'   => ['min' => $rule->min, 'max' => $rule->max],
        ];
    }

    private function recordFee(TransactionLog $parent, Wallet $wallet, array $fee, string $before, string $after): void
    {
        PaymentLogger::log('SafeHavenWebhookController@recordFee started', ['parent_transaction_id' => $parent->id, 'fee_amount' => $fee['fee']]);
        TransactionLog::create([
            'user_id'               => $parent->user_id,
            'wallet_id'             => $wallet->id,
            'type'                  => 'debit',
            'amount'                => $fee['fee'],
            'image'                 => 'https://cdn-icons-png.flaticon.com/512/2331/2331941.png',
            'category'              => 'charges',
            'transaction_reference' => $parent->transaction_reference . '-FEE',
            'service_type'          => 'transaction_fee',
            'amount_before'         => $before,
            'amount_after'          => $after,
            'status'                => 'successful',
            'provider'              => self::PROVIDER,
            'channel'               => self::PROVIDER,
            'currency'              => 'NGN',
            'description'           => 'Charges',
            'paid_at'               => now(),
            'payload'               => json_encode([
                'parent_transaction_id' => $parent->id,
                'fee_calculation'       => $fee,
                'processed_at'          => now()->toIso8601String(),
            ]),
        ]);

        PlatformFee::create([
            'transaction_id'   => $parent->id,
            'user_id'          => $parent->user_id,
            'fee_amount'       => $fee['fee'],
            'fee_percentage'   => $fee['fee_percentage'],
            'provider'         => self::PROVIDER,
            'transaction_type' => 'deposit',
        ]);
        PaymentLogger::log('SafeHavenWebhookController@recordFee completed', ['parent_transaction_id' => $parent->id]);
    }

    /** Pure evaluation. The caller decides whether to lock the wallet, inside its own transaction. */
    private function evaluateTier(User $user, string $balance): array
    {
        PaymentLogger::log('SafeHavenWebhookController@evaluateTier evaluating wallet limit tier', ['user_id' => $user->id, 'balance' => $balance]);
        $tier = $user->tier;
        $isTier3 = strtolower(trim((string) ($tier?->name ?? ''))) === 'tier_3';
        $limit = $isTier3 ? null : $tier?->wallet_balance;

        if ($limit === null) {
            return ['exceeded' => false, 'limit' => null, 'balance' => $balance];
        }

        $limit = $this->money($limit);
        $exceeded = bccomp($balance, $limit, self::SCALE) === 1;

        PaymentLogger::log('SafeHavenWebhookController@evaluateTier tier evaluation complete', ['user_id' => $user->id, 'exceeded' => $exceeded, 'limit' => $limit]);
        return [
            'exceeded' => $exceeded,
            'limit'    => $limit,
            'balance'  => $balance,
        ];
    }

    /* ================================================================== *
     | FEE ABSORPTION (external call, after commit, claimed atomically)
     * ================================================================== */

    /** Runs inside the DB transaction: records the decision only. No external calls. */
    private function planFeeAbsorption(TransactionLog $transaction): bool
    {
        PaymentLogger::log('SafeHavenWebhookController@planFeeAbsorption evaluating fee absorption plan', ['transaction_id' => $transaction->id]);
        $autoSweep = filter_var(Settings::get('should_sweep', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;

        if ($autoSweep) {
            $transaction->update(['fee_sweep_status' => 'handled_by_auto_sweep']);
            PaymentLogger::log('SafeHavenWebhookController@planFeeAbsorption handled by auto sweep', ['transaction_id' => $transaction->id]);
            return false;
        }

        $transaction->update(['fee_sweep_status' => 'pending_absorption']);
        PaymentLogger::log('SafeHavenWebhookController@planFeeAbsorption marked as pending absorption', ['transaction_id' => $transaction->id]);

        return true;
    }


    private function runFeeAbsorption(int $transactionId): void
    {
        PaymentLogger::log('SafeHavenWebhookController@runFeeAbsorption started', ['transaction_id' => $transactionId]);

        // Atomic claim: strictly scoped to inbound SafeHaven deposits only
        $claimed = TransactionLog::whereKey($transactionId)
            ->where('category', 'external_bank_deposit')
            ->where('type', 'credit')
            ->whereIn('fee_sweep_status', ['pending_absorption', 'failed'])
            ->update(['fee_sweep_status' => 'processing']);

        if ($claimed !== 1) {
            PaymentLogger::log('SafeHavenWebhookController@runFeeAbsorption skipped: not an eligible deposit', ['transaction_id' => $transactionId]);
            return;
        }

        $transaction = TransactionLog::with('user')->find($transactionId);
        $virtualAccount = SafeHavenTransaction::where('transaction_log_id', $transactionId)->value('credit_account_number');

        try {
            PaymentLogger::log('SafeHavenWebhookController@runFeeAbsorption executing absorption service call', ['transaction_id' => $transactionId]);
            $this->fee_absorption_service->executeAbsorption(
                [
                    'user_virtual_account' => $virtualAccount,
                    'reference'            => $transaction->transaction_reference,
                ],
                $transaction->user,
                $transaction
            );

            $transaction->update(['fee_sweep_status' => 'completed']);
            PaymentLogger::log('SafeHavenWebhookController@runFeeAbsorption completed successfully', ['transaction_id' => $transactionId]);
        } catch (Throwable $e) {
            PaymentLogger::error('[FEE-ABSORPTION] failed', [
                'transaction_id' => $transactionId,
                'error'          => $e->getMessage(),
            ]);
            $transaction->update(['fee_sweep_status' => 'failed']);
        }
    }


    public function retryFeeAbsorptions(int $limit = 100): int
    {
        PaymentLogger::log('SafeHavenWebhookController@retryFeeAbsorptions started', ['limit' => $limit]);
        $ids = TransactionLog::query()
            ->where('category', 'external_bank_deposit')
            ->where('type', 'credit')
            ->where(fn ($q) => $q
                ->where('fee_sweep_status', 'failed')
                ->orWhere(fn ($q2) => $q2
                    ->where('fee_sweep_status', 'pending_absorption')
                    ->where('updated_at', '<', now()->subMinutes(2))))
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        foreach ($ids as $id) {
            PaymentLogger::log('SafeHavenWebhookController retrying fee absorption', ['transaction_id' => $id]);
            $this->runFeeAbsorption((int) $id);
        }

        PaymentLogger::log('SafeHavenWebhookController@retryFeeAbsorptions finished', ['retried_count' => $ids->count()]);
        return $ids->count();
    }


    /* ================================================================== *
     | REFERRALS
     * ================================================================== */

    private function processReferralReward(User $referee, TransactionLog $transaction, string $depositAmount): void
    {
        PaymentLogger::log('SafeHavenWebhookController@processReferralReward started', ['referee_id' => $referee->id, 'deposit_amount' => $depositAmount]);
        try {
            // Nested transaction => savepoint. A referral failure rolls back ONLY the referral work and
            // never the customer's deposit. This is deliberate.
            $notify = DB::transaction(function () use ($referee, $transaction, $depositAmount) {
                if (Settings::get('referral_status') !== 'active') {
                    return null;
                }

                $rewardAmount = $this->money(Settings::get('referral_fee', 0));
                $minimum = $this->money(Settings::get('referral_minimum_deposit_amount', 0));

                if (bccomp($rewardAmount, '0', self::SCALE) <= 0 || bccomp($depositAmount, $minimum, self::SCALE) < 0) {
                    PaymentLogger::log('SafeHavenWebhookController@processReferralReward criteria not met for reward', ['referee_id' => $referee->id]);
                    return null;
                }

                $referral = Referral::where('referred_id', $referee->id)->lockForUpdate()->first();
                if (!$referral) {
                    PaymentLogger::log('SafeHavenWebhookController@processReferralReward no referral record found for referee', ['referee_id' => $referee->id]);
                    return null;
                }

                // Security guard: block self-referrals
                if ((int) $referral->referrer_id === (int) $referee->id) {
                    PaymentLogger::warning('SafeHavenWebhookController@processReferralReward blocked self-referral', [
                        'referral_id' => $referral->id,
                        'user_id'     => $referee->id,
                    ]);
                    return null;
                }

                if (ReferralReward::where('referral_id', $referral->id)->exists()) {
                    PaymentLogger::log('SafeHavenWebhookController@processReferralReward referral reward already given', ['referral_id' => $referral->id]);
                    return null;
                }

                $referrer = User::with('wallet')->find($referral->referrer_id);
                if (!$referrer || !$referrer->wallet) {
                    PaymentLogger::warning('Referral skipped: referrer or wallet missing', ['referral_id' => $referral->id]);
                    return null;
                }

                $wallet = $this->lockWallet((int) $referrer->wallet->id);
                $before = $this->money($wallet->amount);
                $after = bcadd($before, $rewardAmount, self::SCALE);

                PaymentLogger::log('SafeHavenWebhookController@processReferralReward creating reward transaction log', ['referrer_id' => $referrer->id]);
                $rewardLog = TransactionLog::create([
                    'user_id'               => $referrer->id,
                    'wallet_id'             => $wallet->id,
                    'amount'                => $rewardAmount,
                    'charges'               => '0.00',
                    'amount_before'         => $before,
                    'amount_after'          => $after,
                    'currency'              => 'NGN',
                    'description'           => "Referral bonus for {$referee->first_name} {$referee->last_name}'s first deposit",
                    'status'                => 'successful',
                    'type'                  => 'credit',
                    'category'              => 'referral_reward',
                    'service_type'          => 'referral_bonus',
                    'purpose'               => 'referral_reward',
                    'payable_type'          => Wallet::class,
                    'payable_id'            => $wallet->id,
                    'provider'              => 'system',
                    'transaction_reference' => Utility::txRef('referral', 'system'),
                    'channel'               => 'referral_program',
                    'fee_sweep_status'      => 'skipped_no_fee',
                    'paid_at'               => now(),
                    'provider_response'     => [
                        'referral_id'            => $referral->id,
                        'referee_transaction_id' => $transaction->id,
                        'referee_deposit_amount' => $depositAmount,
                        'note'                   => 'First eligible deposit reward',
                    ],
                ]);

                // Insert the reward row BEFORE crediting: the unique constraints are the real guard,
                // and a violation rolls the whole savepoint back (no manual clawback needed).
                ReferralReward::create([
                    'referrer_id'            => $referrer->id,
                    'referee_id'             => $referee->id,
                    'referral_id'            => $referral->id,
                    'transaction_id'         => $transaction->id,
                    'reward_transaction_id'  => $rewardLog->id,
                    'reward_amount'          => $rewardAmount,
                    'referee_deposit_amount' => $depositAmount,
                    'status'                 => 'paid',
                    'rewarded_at'            => now(),
                ]);

                $wallet->amount = $after;
                $wallet->save();

                $referral->update([
                    'status'        => 'completed',
                    'reward_amount' => $rewardAmount,
                    'rewarded_at'   => now(),
                ]);

                PaymentLogger::log('SafeHavenWebhookController@processReferralReward referrer wallet updated successfully', ['wallet_id' => $wallet->id, 'new_balance' => $after]);

                return ['referrer' => $referrer, 'amount' => $rewardAmount, 'rewardLog' => $rewardLog];
            });

            if ($notify) {
                // Post-commit SafeHaven disbursement from safehaven_referral_account (or safehaven_revenue_account) -> referrer VA
                $preferredProvider = strtolower(trim((string) Settings::get('preferred_provider', '')));
                $shouldAutoSweep = filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);

                if ($preferredProvider === 'safehaven' && !$shouldAutoSweep) {
                    $referrer = $notify['referrer'];
                    $rewardLog = $notify['rewardLog'];
                    $rewardAmount = $notify['amount'];

                    $this->afterCommit[] = [
                        'referral reward SafeHaven disbursement',
                        fn () => \App\Events\UserNgnDisbursementRequested::dispatch(
                            $referrer,
                            $rewardLog,
                            $rewardAmount,
                            'referral_bonus',
                            "Referral Bonus - {$rewardLog->transaction_reference}"
                        ),
                    ];
                }

                $this->queuePush(
                    $notify['referrer'],
                    'Referral Bonus Received! 🎉',
                    "You've earned ₦" . number_format((float) $notify['amount'], 2) . " referral bonus from {$referee->first_name}'s first deposit!"
                );
            }
        } catch (Throwable $e) {
            PaymentLogger::error('Referral reward failed (deposit unaffected)', [
                'referee_id'     => $referee->id,
                'transaction_id' => $transaction->id,
                'error'          => $e->getMessage(),
            ]);
        }
    }

    /* ================================================================== *
     | NOTIFICATIONS (queued for after commit; never affect money flow)
     * ================================================================== */

    private function queueNotification(?User $user, string $event, TransactionLog $transaction, array $payload): void
    {
        if (!$user) {
            return;
        }

        PaymentLogger::log('SafeHavenWebhookController@queueNotification queueing notification', ['event' => $event, 'user_id' => $user->id]);
        $this->afterCommit[] = ["notification:{$event}", function () use ($user, $event, $transaction, $payload) {
            match ($event) {
                'wallet_funding_completed'          => $user->notify(new SafeHavenFundedWallet($transaction, $payload)),
                'virtual_account_funding_completed' => $user->notify(new SafeHavenVirtualAccountDepositNotification($transaction, $payload)),
                'external_bank_transfer_completed'  => $user->notify(new SafeHavenTransferSuccessful($transaction, $payload)),
                'payment_reversed'                  => $user->notify(new SafeHavenTransferReversed($transaction, $payload)),
                default                             => null,
            };
        }];
    }

    private function queuePush(?User $user, string $title, string $message): void
    {
        if (!$user) {
            return;
        }

        PaymentLogger::log('SafeHavenWebhookController@queuePush queueing push notification', ['user_id' => $user->id, 'title' => $title]);
        $this->afterCommit[] = ['push', fn () => event(new PushNotificationEvent($user, $title, $message, ['category' => 'transaction']))];
    }


    /**
     * Entry point for internal reconciliation to replay a verified missed SafeHaven transfer
     * through the exact same durable inbox, idempotency guards, and ledger rules as live webhooks.
     */
    public function ingestAndProcessReconciledEvent(array $payload): array
    {
        $sanitized = $this->sanitizePayloadForStorage($payload);

        $error = $this->validatePayload($sanitized);
        if ($error !== null) {
            return ['status' => 'invalid_payload', 'message' => $error];
        }

        $event   = $this->eventName($sanitized);
        $eventId = $this->ingestEvent($event, $this->eventKey($sanitized), $sanitized);

        return $this->processInboxEvent($eventId);
    }
}
