<?php

namespace App\Services;

use App\Models\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Kreait\Firebase\Factory;
use Throwable;

class FirebaseCredentialsService
{
    public const KEY_ENCRYPTED = 'firebase_service_account_encrypted';
    public const KEY_PROJECT_ID = 'firebase_project_id';
    public const KEY_CLIENT_EMAIL = 'firebase_client_email';
    public const KEY_UPDATED_AT = 'firebase_credentials_updated_at';
    public const KEY_VAPID_KEY = 'firebase_vapid_key';

    private const CACHE_KEY = 'firebase:resolved_service_account_v1';
    private const CACHE_TTL_SECONDS = 300; // 5 minutes

    /**
     * Validate, verify against Kreait Firebase Factory, and store encrypted credentials in `settings`.
     */
    public function saveFromRawJson(string $rawJson, ?string $vapidKey = null): array
    {
        $decoded = $this->validateServiceAccountJson($rawJson);

        // Verify the credentials actually initialize Firebase Messaging before persisting
        try {
            (new Factory())
                ->withServiceAccount($decoded)
                ->createMessaging();
        } catch (Throwable $e) {
            throw new InvalidArgumentException(
                'Firebase credentials failed SDK initialization: ' . $e->getMessage(),
                0,
                $e
            );
        }

        $encrypted = Crypt::encryptString($rawJson);
        $now = now()->toDateTimeString();

        Settings::set(self::KEY_ENCRYPTED, $encrypted);
        Settings::set(self::KEY_PROJECT_ID, (string) $decoded['project_id']);
        Settings::set(self::KEY_CLIENT_EMAIL, (string) $decoded['client_email']);
        Settings::set(self::KEY_UPDATED_AT, $now);

        if ($vapidKey !== null && trim($vapidKey) !== '') {
            Settings::set(self::KEY_VAPID_KEY, trim($vapidKey));
        }

        $this->bustCache();

        return $this->getStatusSummary();
    }

    /**
     * Update only the optional VAPID key without replacing the service account JSON.
     */
    public function saveVapidKey(?string $vapidKey): void
    {
        Settings::set(self::KEY_VAPID_KEY, $vapidKey !== null ? trim($vapidKey) : '');
        $this->bustCache();
    }

    /**
     * Resolve Firebase service account credentials dynamically in priority order:
     *  1. Encrypted DB setting (`firebase_service_account_encrypted`)
     *  2. `FIREBASE_CREDENTIALS_BASE64` environment variable
     *  3. Local `config/firebase.json` file fallback
     *
     * Returns a PHP array suitable for `Factory::withServiceAccount($array)` (zero disk writes).
     */
    public function resolveServiceAccount(): ?array
    {
        $resolved = Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, function (): array {
            // 1. Database encrypted credentials
            $encrypted = Settings::get(self::KEY_ENCRYPTED);
            if (is_string($encrypted) && trim($encrypted) !== '') {
                try {
                    $raw = Crypt::decryptString($encrypted);
                    $decoded = $this->validateServiceAccountJson($raw);
                    return ['source' => 'database', 'credentials' => $decoded];
                } catch (Throwable $e) {
                    Log::error('[FIREBASE-CREDS] Failed to decrypt/decode DB credentials: ' . $e->getMessage());
                }
            }

            // 2. Optional FIREBASE_CREDENTIALS_BASE64 config fallback
            $envBase64 = config('services.fcm.credentials_base64');
            if (is_string($envBase64) && trim($envBase64) !== '') {
                try {
                    $raw = base64_decode(trim($envBase64), true);
                    if ($raw !== false) {
                        $decoded = $this->validateServiceAccountJson($raw);
                        return ['source' => 'env', 'credentials' => $decoded];
                    }
                } catch (Throwable $e) {
                    Log::error('[FIREBASE-CREDS] Failed to decode FIREBASE_CREDENTIALS_BASE64: ' . $e->getMessage());
                }
            }

            // 3. Local config/firebase.json file fallback
            $filePath = base_path('config/firebase.json');
            if (is_file($filePath) && is_readable($filePath)) {
                try {
                    $raw = file_get_contents($filePath);
                    if (is_string($raw) && $raw !== '') {
                        $decoded = $this->validateServiceAccountJson($raw);
                        return ['source' => 'file', 'credentials' => $decoded];
                    }
                } catch (Throwable $e) {
                    Log::error('[FIREBASE-CREDS] Failed to read local config/firebase.json: ' . $e->getMessage());
                }
            }

            return ['source' => 'none', 'credentials' => null];
        });

        return is_array($resolved['credentials'] ?? null) ? $resolved['credentials'] : null;
    }

    /**
     * Return non-secret status summary for admin UI (NEVER exposes private_key).
     */
    public function getStatusSummary(): array
    {
        $source = 'none';
        $projectId = null;
        $clientEmail = null;
        $updatedAt = Settings::get(self::KEY_UPDATED_AT);
        $vapidKey = Settings::get(self::KEY_VAPID_KEY);

        $credentials = $this->resolveServiceAccount();
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached) && !empty($cached['source'])) {
            $source = (string) $cached['source'];
        }

        if (is_array($credentials)) {
            $projectId = (string) ($credentials['project_id'] ?? Settings::get(self::KEY_PROJECT_ID));
            $clientEmail = (string) ($credentials['client_email'] ?? Settings::get(self::KEY_CLIENT_EMAIL));
        } elseif ($source === 'database') {
            $projectId = Settings::get(self::KEY_PROJECT_ID);
            $clientEmail = Settings::get(self::KEY_CLIENT_EMAIL);
        }

        return [
            'configured'   => $credentials !== null,
            'source'       => $source,
            'project_id'   => $projectId ?: null,
            'client_email' => $clientEmail ?: null,
            'updated_at'   => $source === 'database' ? ($updatedAt ?: null) : null,
            'vapid_key'    => $vapidKey ?: null,
        ];
    }

    /**
     * Remove DB-stored Firebase credentials and bust cache immediately.
     */
    public function clear(): void
    {
        Settings::whereIn('key', [
            self::KEY_ENCRYPTED,
            self::KEY_PROJECT_ID,
            self::KEY_CLIENT_EMAIL,
            self::KEY_UPDATED_AT,
        ])->delete();

        $this->bustCache();
    }

    public function bustCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Validate that a raw JSON string is a valid Firebase service account JSON.
     */
    private function validateServiceAccountJson(string $rawJson): array
    {
        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('Uploaded file is not valid JSON.');
        }

        if (($decoded['type'] ?? null) !== 'service_account') {
            throw new InvalidArgumentException('Invalid Firebase credentials: "type" must be "service_account".');
        }

        foreach (['project_id', 'private_key', 'client_email'] as $requiredField) {
            if (empty($decoded[$requiredField]) || !is_string($decoded[$requiredField])) {
                throw new InvalidArgumentException("Invalid Firebase credentials: missing non-empty \"{$requiredField}\".");
            }
        }

        return $decoded;
    }
}
