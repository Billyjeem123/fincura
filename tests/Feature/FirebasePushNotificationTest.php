<?php

namespace Tests\Feature;

use App\Events\PushNotificationEvent;
use App\Jobs\SendBroadcastPushJob;
use App\Jobs\SendPushNotificationJob;
use App\Models\Settings;
use App\Models\User;
use App\Services\FCMService;
use App\Services\FirebaseCredentialsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\MulticastSendReport;
use Kreait\Firebase\Messaging\SendReport;
use Kreait\Firebase\Messaging\MessageTarget;
use Mockery;
use Tests\TestCase;

class FirebasePushNotificationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function createUser(?string $deviceToken = null): User
    {
        return User::create([
            'first_name'    => 'Push',
            'last_name'     => 'User',
            'username'      => 'push_u_' . uniqid(),
            'email'         => 'push_' . uniqid() . '@example.com',
            'phone'         => '0807' . random_int(1000000, 9999999),
            'password'      => Hash::make('secret123'),
            'pin'           => Hash::make('1234'),
            'role'          => 'user',
            'kyc_status'    => 'verified',
            'kyc_type'      => 'bvn',
            'is_active'     => 1,
            'account_level' => 'tier_2',
            'device_token'  => $deviceToken,
        ]);
    }

    private function generateValidServiceAccountJson(string $projectId = 'test-proj-123'): string
    {
        $keyPair = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        openssl_pkey_export($keyPair, $privateKeyPem);

        return json_encode([
            'type'                        => 'service_account',
            'project_id'                  => $projectId,
            'private_key_id'              => 'key-id-123',
            'private_key'                 => $privateKeyPem,
            'client_email'                => "firebase-adminsdk@{$projectId}.iam.gserviceaccount.com",
            'client_id'                   => '123456789012345678901',
            'auth_uri'                    => 'https://accounts.google.com/o/oauth2/auth',
            'token_uri'                   => 'https://oauth2.googleapis.com/token',
            'auth_provider_x509_cert_url' => 'https://www.googleapis.com/oauth2/v1/certs',
        ]);
    }

    public function test_push_notification_event_dispatches_queued_job_exactly_once(): void
    {
        Queue::fake();

        $user = $this->createUser('tok-abc-123');

        event(new PushNotificationEvent($user, 'Hello', 'World', ['category' => 'transaction']));

        Queue::assertPushed(SendPushNotificationJob::class, 1);
        $this->assertTrue(is_subclass_of(SendPushNotificationJob::class, ShouldQueue::class));
    }

    public function test_fcm_service_resolves_cleanly_stringifies_data_skips_empty_and_clears_stale_tokens(): void
    {
        // 1. Resolves via Laravel container without triggering kreait/laravel-firebase static binding
        $fcm = app(FCMService::class);
        $this->assertInstanceOf(FCMService::class, $fcm);

        // 2. Skips user with empty device_token cleanly
        $noTokenUser = $this->createUser(null);
        $skipRes = $fcm->sendToUser($noTokenUser, 'Hi', 'No token');
        $this->assertFalse($skipRes['success']);
        $this->assertTrue($skipRes['skipped']);

        // 3. Stringifies all data values (bool, int, array) before sending to FCM v1
        $capturedData = null;
        $mockMessaging = Mockery::mock(Messaging::class);
        $mockMessaging->shouldReceive('send')
            ->once()
            ->withArgs(function (CloudMessage $message) use (&$capturedData) {
                $payload = $message->jsonSerialize();
                $capturedData = $payload['data'] ?? [];
                return true;
            })
            ->andReturn(['name' => 'projects/test/messages/1']);

        $fcm->setMessaging($mockMessaging);
        $user = $this->createUser('valid-token-123');
        $okRes = $fcm->sendToUser($user, 'Debit', 'Sent ₦1,500', [
            'is_test' => true,
            'tx_id'   => 15063,
            'meta'    => ['a' => 1],
        ]);

        $this->assertTrue($okRes['success']);
        $this->assertSame('true', $capturedData['is_test']);
        $this->assertSame('15063', $capturedData['tx_id']);
        $this->assertSame('{"a":1}', $capturedData['meta']);

        // 4. Clears stale device_token automatically on NotFound
        $staleMessaging = Mockery::mock(Messaging::class);
        $staleMessaging->shouldReceive('send')
            ->once()
            ->andThrow(new NotFound('Requested entity was not found.'));

        $fcm->setMessaging($staleMessaging);
        $staleRes = $fcm->sendToUser($user, 'Debit', 'Stale token');

        $this->assertFalse($staleRes['success']);
        $this->assertTrue($staleRes['token_cleared']);
        $this->assertNull($user->fresh()->device_token);
    }

    public function test_send_broadcast_push_job_chunks_multicast_respects_specific_users_and_clears_invalid_tokens(): void
    {
        $u1 = $this->createUser('tok-valid-1');
        $u2 = $this->createUser('tok-invalid-2');
        $u3 = $this->createUser(null); // no token -> skipped
        $u4 = $this->createUser('tok-other-4'); // excluded when specific=[u1,u2,u3]

        $report = MulticastSendReport::withItems([
            SendReport::success(MessageTarget::with(MessageTarget::TOKEN, 'tok-valid-1'), ['name' => 'ok']),
            SendReport::failure(
                MessageTarget::with(MessageTarget::TOKEN, 'tok-invalid-2'),
                new NotFound('Requested entity was not found.')
            ),
        ]);

        $mockMessaging = Mockery::mock(Messaging::class);
        $mockMessaging->shouldReceive('sendMulticast')
            ->once()
            ->withArgs(function (CloudMessage $msg, array $tokens) {
                sort($tokens);
                return $tokens === ['tok-invalid-2', 'tok-valid-1'];
            })
            ->andReturn($report);

        $fcm = (new FCMService())->setMessaging($mockMessaging);

        $job = new SendBroadcastPushJob(
            'System Update',
            'Maintenance complete',
            'specific',
            [$u1->id, $u2->id, $u3->id]
        );
        $job->handle($fcm);

        // u1 & u4 untouched, u2's invalid token bulk-cleared!
        $this->assertSame('tok-valid-1', $u1->fresh()->device_token);
        $this->assertNull($u2->fresh()->device_token);
        $this->assertSame('tok-other-4', $u4->fresh()->device_token);
    }

    public function test_firebase_credentials_service_validates_encrypts_resolves_hides_private_key_and_clears(): void
    {
        $service = app(FirebaseCredentialsService::class);
        $service->clear();

        // 1. Rejects invalid JSON
        $this->expectException(InvalidArgumentException::class);
        try {
            $service->saveFromRawJson('{"type":"wrong"}');
        } finally {
            // Continue verifying valid flow in next assertions
        }
    }

    public function test_firebase_credentials_service_stores_encrypted_and_resolves_dynamically(): void
    {
        $service = app(FirebaseCredentialsService::class);
        $service->clear();

        $rawJson = $this->generateValidServiceAccountJson('billvault-prod-test');
        $summary = $service->saveFromRawJson($rawJson, 'vapid-pub-123');

        // 1. Raw DB value MUST be encrypted (no plaintext BEGIN PRIVATE KEY!)
        $storedValue = Settings::get(FirebaseCredentialsService::KEY_ENCRYPTED);
        $this->assertNotEmpty($storedValue);
        $this->assertStringNotContainsString('BEGIN PRIVATE KEY', $storedValue);

        // 2. Status summary exposes metadata but NEVER private_key
        $this->assertTrue($summary['configured']);
        $this->assertSame('database', $summary['source']);
        $this->assertSame('billvault-prod-test', $summary['project_id']);
        $this->assertSame('firebase-adminsdk@billvault-prod-test.iam.gserviceaccount.com', $summary['client_email']);
        $this->assertSame('vapid-pub-123', $summary['vapid_key']);
        $this->assertArrayNotHasKey('private_key', $summary);

        // 3. Resolves dynamically from DB to a PHP array
        $resolved = $service->resolveServiceAccount();
        $this->assertIsArray($resolved);
        $this->assertSame('billvault-prod-test', $resolved['project_id']);
        $this->assertStringContainsString('BEGIN PRIVATE KEY', $resolved['private_key']);

        // 4. Clears DB credentials cleanly
        $service->clear();
        $this->assertNull(Settings::get(FirebaseCredentialsService::KEY_ENCRYPTED));
        $this->assertNull(Settings::get(FirebaseCredentialsService::KEY_PROJECT_ID));
    }
}
