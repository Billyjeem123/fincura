<?php

namespace App\Services\AI;

use App\Helpers\Utility;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use thiagoalessio\TesseractOCR\TesseractOCR;

class AiNluService
{
    /**
     * @var IntentRegistry
     */
    private IntentRegistry $intentRegistry;

    public function __construct(IntentRegistry $intentRegistry)
    {
        $this->intentRegistry = $intentRegistry;
    }

    /**
     * Parse query with optional image support
     *
     * @param string $query User's text query
     * @param array $context Conversation context
     * @param string|null $imagePath Path to uploaded image or base64 string
     * @return array
     */
    public function parse(string $query, array $context = [], ?string $imagePath = null): array
    {
        try {
            $provider = config('ai.provider', 'openai');
            if ($provider !== 'openai') {
                return $this->fallbackParse($query, $context, $imagePath);
            }

            $apiKey = config('ai.openai_api_key');
            $model = config('ai.model', 'gpt-4o-mini');
            if (!$apiKey) {
                return $this->fallbackParse($query, $context, $imagePath);
            }

            $system = $this->buildSystemPrompt();
            $userContent = $this->buildUserContent($query, $context, $imagePath);

            $schema = [
                'type' => 'object',
                'properties' => [
                    'intent' => ['type' => 'string'],
                    'params' => ['type' => 'object'],
                    'missing' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'follow_up' => ['type' => 'string'],
                    'image_extracted_data' => ['type' => 'object']
                ],
                'required' => ['intent', 'params', 'missing']
            ];

            $prompt = [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $userContent]
            ];

            $response = Http::withToken($apiKey)
                ->timeout(30)
                ->baseUrl(config('ai.openai_base', 'https://api.openai.com'))
                ->post('/v1/chat/completions', [
                    'model' => $model,
                    'messages' => $prompt,
                    'temperature' => 0.1,
                    'max_tokens' => 1000,
                    'response_format' => [
                        'type' => 'json_schema',
                        'json_schema' => ['name' => 'intent_schema', 'schema' => $schema]
                    ]
                ]);

            if (!$response->ok()) {
                Log::warning('OpenAI NLU error', [
                    'status' => $response->status(),
                    'body' => $response->body()
                ]);
                return $this->fallbackParse($query, $context, $imagePath);
            }

            $content = data_get($response->json(), 'choices.0.message.content');
            $data = json_decode($content, true);

            if (!is_array($data)) {
                return [
                    'success' => false,
                    'message' => 'Invalid AI response',
                    'data' => ['raw' => $content]
                ];
            }

            // Run regex extraction as a fallback/enhancement
            $regexParams = $this->extractParamsFromText($query);
            if (isset($data['params'])) {
                // Merge regex params only if they are missing from the AI response
                foreach ($regexParams as $key => $value) {
                    if (empty($data['params'][$key])) {
                        $data['params'][$key] = $value;
                    }
                }
            } else {
                $data['params'] = $regexParams;
            }


            Log::info('Image NLU Success', [
                'has_image' => !empty($imagePath),
                'extracted' => $data['image_extracted_data'] ?? null
            ]);

            return ['success' => true, 'data' => $data];

        } catch (\Throwable $e) {
            Log::error('AiNluService.parse error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return $this->fallbackParse($query, $context, $imagePath);
        }
    }

    /**
     * Build system prompt with image understanding instructions
     */
    private function buildSystemPrompt(): string
    {
        $intentPrompt = $this->buildIntentPrompt();

        return <<<TXT
You are an AI Intent Router + NLU Engine for a Nigerian fintech platform with IMAGE READING capabilities.

CORE CAPABILITIES:
1. Detect exactly one intent from user query
2. Extract structured parameters from text AND images
3. Identify missing required parameters
4. Provide follow-up questions if needed

{$intentPrompt}

IMAGE UNDERSTANDING:
When an image is provided, extract ALL visible relevant data:
- For electricity bills: meter number, disco name, amount due, customer name, address
- For bank receipts: account number, account name, bank name, amount, reference
- For airtime: phone numbers, network logos/names, amounts
- For any bill/receipt: reference numbers, dates, amounts, provider names
- For ID cards: account numbers visible on cards
- General text: any numbers, names, amounts that might be relevant

EXTRACTION RULES:
- Nigerian phone numbers: 080xxxxxxxx, 081xxxxxxxx, 090xxxxxxxx, 070xxxxxxxx formats
- Meter numbers: Usually 11-13 digits
- Account numbers: 10 digits (NUBAN format)
- Amounts: Look for ₦, NGN, Naira symbols or context like "Amount:", "Total:", "Pay:"
- Transaction PIN: A 4-digit number, often provided last.
- DISCOs: Ikeja Electric, Eko Electricity, Abuja Electric, Ibadan Electric, Enugu Electric, Port Harcourt Electric, Jos Electric, Kaduna Electric, Kano Electric, Yola Electric, Benin Electric
- Networks: MTN, GLO, Airtel, 9Mobile
- Banks: All Nigerian banks (Access, GTBank, UBA, First Bank, Zenith, etc.)

RESPONSE FORMAT (STRICT JSON):
{
  "intent": "buy_airtime|buy_electricity|create_virtual_card|bank_transfer|wallet_fund",
  "params": {
    "amount": 5000,
    "phone_number": "08012345678",
    "transaction_pin": "1234",
    "meter_number": "12345678901",
    "disco": "ikeja",
    "account_number": "0123456789",
    "bank_name": "Access Bank",
    "network": "mtn"
  },
  "missing": [],
  "follow_up": "I've extracted your meter number 12345678901 from the bill. Please provide your transaction PIN to complete the payment.",
  "image_extracted_data": {
    "meter_number": "12345678901",
    "disco": "Ikeja Electric",
    "amount_due": "5000",
    "customer_name": "John Doe"
  }
}

CRITICAL RULES:
- Never hallucinate data not present in text or image
- If image is blurry/unclear, note in follow_up
- Combine text query intent with image data
- Prioritize image data over conflicting text data
- Return null for follow_up if all required data present
TXT;
    }

    private function buildIntentPrompt(): string
    {
        $intentMap = $this->intentRegistry->getMapping();
        $prompt = "SUPPORTED INTENTS:\n";

        foreach ($intentMap as $intent => $details) {
            $prompt .= "- {$intent}: {$details['description']}\n";
        }

        return $prompt;
    }

    /**
     * Build user content with optional image
     */
    private function buildUserContent(string $query, array $context, ?string $imagePath): array
    {
        $content = [
            [
                'type' => 'text',
                'text' => json_encode([
                    'query' => $query,
                    'context' => $context,
                    'now' => now()->toDateTimeString(),
                    'has_image' => !empty($imagePath)
                ])
            ]
        ];

        if ($imagePath) {
            $imageData = $this->prepareImageData($imagePath);
            if ($imageData) {
                $content[] = [
                    'type' => 'image_url',
                    'image_url' => [
                        'url' => $imageData,
                        'detail' => 'high'
                    ]
                ];
            }
        }

        return $content;
    }

    /**
     * Prepare image data for API (convert to base64 data URL)
     */
    private function prepareImageData(string $imagePath): ?string
    {
        try {
            if (str_starts_with($imagePath, 'data:image/')) {
                return $imagePath;
            }
            if (str_starts_with($imagePath, 'http://') || str_starts_with($imagePath, 'https://')) {
                Utility::assertSafeExternalUrl($imagePath);
                return $imagePath;
            }

            $safePath = $this->resolveImagePath($imagePath);
            if ($safePath && is_file($safePath)) {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mimeType = $finfo ? finfo_file($finfo, $safePath) : null;
                if ($finfo) {
                    finfo_close($finfo);
                }

                if (!$mimeType || !str_starts_with($mimeType, 'image/')) {
                    Log::warning('Rejected non-image file in AiNluService', ['mime' => $mimeType]);
                    return null;
                }

                $imageContent = file_get_contents($safePath);
                $base64 = base64_encode($imageContent);
                return "data:{$mimeType};base64,{$base64}";
            }

            Log::warning('Image not found or outside allowed public storage directory', ['path' => $imagePath]);
            return null;

        } catch (\Throwable $e) {
            Log::error('Image preparation error: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Fallback parser with OCR image processing
     */
    private function fallbackParse(string $query, array $context = [], ?string $imagePath = null): array
    {
        $query = mb_strtolower($query);
        $intent = null;
        $params = [];
        $imageExtractedData = null;

        if ($imagePath) {
            Log::info('Fallback: Processing image with OCR');
            $ocrResult = $this->extractTextFromImage($imagePath);

            if ($ocrResult['success'] && !empty($ocrResult['text'])) {
                $imageExtractedData = $this->parseOcrText($ocrResult['text']);

                $params = array_merge($params, $imageExtractedData['params'] ?? []);

                if (!$intent && isset($imageExtractedData['suggested_intent'])) {
                    $intent = $imageExtractedData['suggested_intent'];
                }

                Log::info('OCR extraction complete', [
                    'extracted_params' => $imageExtractedData['params'] ?? [],
                    'suggested_intent' => $imageExtractedData['suggested_intent'] ?? null
                ]);
            }
        }

        if (!$intent) {
            if (str_contains($query, 'airtime') || str_contains($query, 'recharge')) {
                $intent = 'buy_airtime';
            } elseif (str_contains($query, 'electric') || str_contains($query, 'power') || str_contains($query, 'light')) {
                $intent = 'buy_electricity';
            } elseif (str_contains($query, 'virtual card') || str_contains($query, 'create card')) {
                $intent = 'create_virtual_card';
            } elseif (str_contains($query, 'send') || str_contains($query, 'transfer')) {
                $intent = 'bank_transfer';
            } elseif (str_contains($query, 'fund') && str_contains($query, 'wallet')) {
                $intent = 'wallet_fund';
            }
        }

        $textParams = $this->extractParamsFromText($query);

        $params = array_merge($params, $textParams);

        return [
            'success' => true,
            'data' => [
                'intent' => $intent,
                'params' => $params,
                'missing' => [],
                'follow_up' => null,
                'image_extracted_data' => $imageExtractedData
            ]
        ];
    }

    /**
     * Extract text from an image using OCR
     */
    private function extractTextFromImage(string $imagePath): array
    {
        try {
            $realPath = $this->resolveImagePath($imagePath);

            if (!$realPath || !file_exists($realPath)) {
                return ['success' => false, 'text' => '', 'error' => 'Image not found'];
            }

            if (class_exists(TesseractOCR::class)) {
                $ocr = new TesseractOCR($realPath);
                $text = $ocr->run();

                return [
                    'success' => true,
                    'text' => $text,
                    'method' => 'tesseract'
                ];
            }

            Log::warning('Tesseract OCR not available, using basic extraction');

            return [
                'success' => false,
                'text' => '',
                'error' => 'OCR library not available. Install tesseract-ocr and thiagoalessio/tesseract_ocr package.'
            ];

        } catch (\Throwable $e) {
            Log::error('OCR extraction error: ' . $e->getMessage());
            return [
                'success' => false,
                'text' => '',
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Resolve image path strictly inside storage/app/public to prevent LFI / path traversal
     */
    private function resolveImagePath(string $imagePath): ?string
    {
        $allowedRoot = realpath(storage_path('app/public'));
        if (!$allowedRoot) {
            return null;
        }
        $normalizedRoot = rtrim(str_replace('\\', '/', $allowedRoot), '/') . '/';

        $candidates = [
            $imagePath,
            storage_path('app/public/' . ltrim($imagePath, '/\\')),
        ];

        foreach ($candidates as $candidate) {
            $real = realpath($candidate);
            if ($real && is_file($real)) {
                $normalizedReal = str_replace('\\', '/', $real);
                if (str_starts_with($normalizedReal, $normalizedRoot)) {
                    return $real;
                }
            }
        }

        return null;
    }

    /**
     * Parse OCR text to extract structured data
     */
    private function parseOcrText(string $text): array
    {
        $text = mb_strtolower($text);
        $params = [];
        $suggestedIntent = null;
        $rawData = [];

        if (preg_match('/(?:meter\s*(?:no|number)?[\s:]*)?(\d{11,13})/', $text, $m)) {
            $params['meter_number'] = $m[1];
            $rawData['meter_number'] = $m[1];
            if (!$suggestedIntent) $suggestedIntent = 'buy_electricity';
        }

        if (preg_match('/\b(0[789][01]\d{8})\b/', $text, $m)) {
            $params['phone_number'] = $m[1];
            $rawData['phone_number'] = $m[1];
        }

        if (preg_match('/(?:account\s*(?:no|number)?[\s:]*)?(\d{10})\b/', $text, $m)) {
            $params['account_number'] = $m[1];
            $rawData['account_number'] = $m[1];
            if (!$suggestedIntent) $suggestedIntent = 'bank_transfer';
        }

        $amountPatterns = [
            '/(?:amount|total|pay|due)[\s:]*[₦n]?\s*([\d,]+(?:\.\d{2})?)/i',
            '/[₦n]\s*([\d,]+(?:\.\d{2})?)/i',
            '/([\d,]+(?:\.\d{2})?)\s*(?:naira|ngn)/i'
        ];

        foreach ($amountPatterns as $pattern) {
            if (preg_match($pattern, $text, $m)) {
                $amount = str_replace(',', '', $m[1]);
                $params['amount'] = (int)floatval($amount);
                $rawData['amount'] = $params['amount'];
                break;
            }
        }

        $discos = [
            'ikeja' => ['ikeja', 'ikedc', 'ikeja electric'],
            'eko' => ['eko', 'ekedc', 'eko electric'],
            'abuja' => ['abuja', 'aedc', 'abuja electric'],
            'ibadan' => ['ibadan', 'ibedc', 'ibadan electric'],
            'enugu' => ['enugu', 'eedc', 'enugu electric'],
            'port harcourt' => ['port harcourt', 'phedc', 'ph electric'],
            'jos' => ['jos', 'jedc', 'jos electric'],
            'kaduna' => ['kaduna', 'kaedco', 'kaduna electric'],
            'kano' => ['kano', 'kedco', 'kano electric'],
            'benin' => ['benin', 'bedc', 'benin electric']
        ];

        foreach ($discos as $key => $patterns) {
            foreach ($patterns as $pattern) {
                if (str_contains($text, $pattern)) {
                    $params['disco'] = $key;
                    $rawData['disco'] = ucwords($key) . ' Electric';
                    if (!$suggestedIntent) $suggestedIntent = 'buy_electricity';
                    break 2;
                }
            }
        }

        $networks = ['mtn', 'glo', 'airtel', '9mobile', 'etisalat'];
        foreach ($networks as $network) {
            if (str_contains($text, $network)) {
                $params['network'] = ($network === 'etisalat') ? '9mobile' : $network;
                $params['product_code'] = $params['network'];
                $rawData['network'] = strtoupper($params['network']);
                if (!$suggestedIntent) $suggestedIntent = 'buy_airtime';
                break;
            }
        }

        if (preg_match('/(?:customer\s*name|name)[\s:]+([a-z\s]{3,50})/i', $text, $m)) {
            $rawData['customer_name'] = trim($m[1]);
        }

        $banks = [
            'access' => 'Access Bank',
            'gtbank' => 'GTBank',
            'guaranty trust' => 'GTBank',
            'uba' => 'UBA',
            'united bank' => 'UBA',
            'first bank' => 'First Bank',
            'zenith' => 'Zenith Bank',
            'fidelity' => 'Fidelity Bank',
            'union bank' => 'Union Bank',
            'stanbic' => 'Stanbic IBTC',
            'sterling' => 'Sterling Bank',
            'fcmb' => 'FCMB',
            'ecobank' => 'Ecobank',
            'wema' => 'Wema Bank',
            'polaris' => 'Polaris Bank'
        ];

        foreach ($banks as $key => $name) {
            if (str_contains($text, $key)) {
                $params['bank_name'] = $name;
                $rawData['bank_name'] = $name;
                break;
            }
        }

        return [
            'params' => $params,
            'suggested_intent' => $suggestedIntent,
            'raw_data' => $rawData,
            'ocr_text' => $text
        ];
    }

    /**
     * Extract parameters from text query
     */
    private function extractParamsFromText(string $query): array
    {
        $params = [];

        if (preg_match('/(\d+(?:\.\d+)?)\s*k\b/i', $query, $m)) {
            $params['amount'] = (float)$m[1] * 1000;
        } elseif (preg_match('/[₦n]\s*([\d,]+)/i', $query, $m)) {
            $params['amount'] = (int)str_replace(',', '', $m[1]);
        } elseif (preg_match('/([\d,]+)\s*(naira|ngn)/i', $query, $m)) {
            $params['amount'] = (int)str_replace(',', '', $m[1]);
        }

        if (preg_match('/\b(0[789][01]\d{8})\b/', $query, $m)) {
            $params['phone_number'] = $m[1];
        }

        if (preg_match('/\b(mtn|glo|airtel|9mobile|etisalat)\b/i', $query, $m)) {
            $network = strtolower($m[1]);
            $params['network'] = ($network === 'etisalat') ? '9mobile' : $network;
            $params['product_code'] = $params['network'];
        }

        if (preg_match('/(?<!\d)(\d{4})(?!\d)/', $query, $m)) {
            $val = $m[1];
            if (isset($params['amount']) && isset($params['phone_number'])) {
                $params['transaction_pin'] = $val;
            }
        }

        if (preg_match('/\b(?!0[789][01])\d{11,13}\b/', $query, $m)) {
            $params['meter_number'] = $m[1];
        }

        if (preg_match('/\b(ikeja|eko|abuja|ibadan|enugu|port harcourt|jos|kaduna|kano|yola|benin)\b/i', $query, $m)) {
            $params['disco'] = strtolower($m[1]);
        }

        if (preg_match('/\b(\d{10})\b/', $query, $m)) {
            $params['account_number'] = $m[1];
        }

        return $params;
    }
}
