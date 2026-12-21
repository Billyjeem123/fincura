<?php

namespace App\Http\Controllers\v1\AI;

use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Models\TransactionLog;
use App\Services\AI\AiNluService;
use App\Services\AI\IntentRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Foundation\Http\FormRequest;


class AiAssistantController extends Controller
{
    protected AiNluService $nluService;
    protected IntentRegistry $intentRegistry;

    public function __construct(AiNluService $nluService, IntentRegistry $intentRegistry)
    {
        $this->nluService = $nluService;
        $this->intentRegistry = $intentRegistry;
    }

    /**
     * Process AI chat message with an optional image
     *
     * POST /api/v1/ai/chat
     */
    public function chat(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'message' => 'required|string|max:1000',
            'image' => 'nullable|image|max:10240',
            'image_url' => 'nullable|url',
            'context' => 'nullable|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $message = $request->input('message');
            $context = $request->input('context', []);
            $imagePath = null;

            if ($request->hasFile('image')) {
                $image = $request->file('image');
                $detectedExt = strtolower((string) $image->extension());
                if (!in_array($detectedExt, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Unsupported image file format.',
                    ], 422);
                }
                $storedRelativePath = $image->store('ai-uploads', 'public');
                $imagePath = storage_path('app/public/' . $storedRelativePath);

                Log::info('Image uploaded', ['path' => $storedRelativePath]);
            }
            elseif ($request->filled('image_url')) {
                $imagePath = $request->input('image_url');
                try {
                    Utility::assertSafeExternalUrl($imagePath);
                } catch (\InvalidArgumentException $urlEx) {
                    return response()->json([
                        'success' => false,
                        'message' => $urlEx->getMessage(),
                    ], 422);
                }
            }

            $nluResult = $this->nluService->parse($message, $context, $imagePath);

            if (!$nluResult['success']) {
                return response()->json([
                    'success' => false,
                    'message' => $nluResult['message'] ?? 'Failed to process request',
                ], 500);
            }

            $data = $nluResult['data'];
            $intent = $data['intent'] ?? null;
            $params = $data['params'] ?? [];
            $missing = $data['missing'] ?? [];
            $imageData = $data['image_extracted_data'] ?? null;

            if (!$intent) {
                return response()->json([
                    'success' => true,
                    'requires_clarification' => true,
                    'message' => $data['follow_up'] ?? "I'm not sure what you'd like to do. Could you please clarify?",
                    'image_data' => $imageData,
                ]);
            }

            $intentConfig = $this->intentRegistry->getMapping($intent);
            if (!$intentConfig) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unsupported operation',
                ], 400);
            }

            $requiredFields = $intentConfig['required'];

            [$enrichedParams, $missingFromEnrich, $enrichMessage] = $this->intentRegistry->enrich(
                $intent,
                $params,
                $request->user()
            );

            $allMissingFields = [];
            foreach ($requiredFields as $field) {
                if (empty($enrichedParams[$field])) {
                    $allMissingFields[] = $field;
                }
            }
            $allMissingFields = array_merge($allMissingFields, $missingFromEnrich);
            $allMissingFields = array_unique($allMissingFields);


            if (!empty($allMissingFields)) {
                $confirmation = $this->intentRegistry->generateConfirmation($intent, $enrichedParams, $allMissingFields);
                $followUp = $enrichMessage ?? $this->intentRegistry->generateFollowUp($intent, $allMissingFields, $enrichedParams);

                return response()->json([
                    'success' => false,
                    'message' => 'More information required',
                    'data' => [
                        'intent' => $intent,
                        'confirmation' => $confirmation,
                        'missing' => $allMissingFields,
                        'follow_up' => $followUp,
                        'context' => [
                            'intent' => $intent,
                            'params' => $enrichedParams,
                        ],
                    ],
                ]);
            }

            return $this->executeIntent($intent, $enrichedParams, $intentConfig, $request->user(), $imageData);

        } catch (\Throwable $e) {
            Log::error('AI Chat Error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while processing your request',
            ], 500);
        }
    }

    /**
     * Execute the intent action
     */
    /**
     * Execute the intent action
     */
    private function executeIntent(string $intent, array $params, array $config, $user, ?array $imageData)
    {
        try {
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthenticated.',
                ], 401);
            }

            if (($user->is_ban ?? false) || ($user->is_restricted ?? false) || ($user->status ?? '') === 'suspended') {
                return response()->json([
                    'success' => false,
                    'message' => 'Your account is currently restricted from performing this operation.',
                ], 403);
            }

            if (!RateLimiter::attempt("ai_intent_exec:{$user->id}", 5, fn () => true, 60)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Too many action requests. Please wait a minute before trying again.',
                ], 429);
            }

            if (in_array($intent, ['create_virtual_card', 'get_virtual_card'], true) && $user->account_level !== 'tier_3') {
                return response()->json([
                    'success' => false,
                    'message' => 'Tier 3 KYC verification is required for card operations.',
                ], 403);
            }

            $debitIntents = ['buy_airtime', 'buy_data', 'buy_electricity', 'bank_transfer'];
            if (in_array($intent, $debitIntents, true) && isset($params['amount']) && (float) $params['amount'] > 0) {
                [$limitOk, $limitMessage] = TransactionLog::checkLimits($user, (float) $params['amount']);
                if (!$limitOk) {
                    return response()->json([
                        'success' => false,
                        'message' => $limitMessage,
                    ], 403);
                }
            }

            $safeParamsLog = $params;
            unset($safeParamsLog['transaction_pin']);
            Log::info('Executing Intent', ['intent' => $intent, 'user_id' => $user->id, 'params' => $safeParamsLog]);
            [$controller, $method] = $config['handler'];
            $payload = $config['payload']($params);

            $controllerInstance = app($controller);
            $request = $this->resolveRequest($config['request'], $payload, $user, $controller, $method);

            // Validate
            try {
                $request->validateResolved();
            } catch (\Illuminate\Validation\ValidationException $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation error',
                    'errors' => $e->errors(),
                ], 422);
            }

            // Call the controller method with the request
            $result = $controllerInstance->$method($request);

            $responseData = $result->getData(true);

            $handlerResultData = $responseData['data'] ?? $responseData;

            $isSuccessful = $responseData['status'] ?? $responseData['success'] ?? false;
            $responseMessage = $isSuccessful
                ? $this->getSuccessMessage($intent, $params, $responseData)
                : ($responseData['message'] ?? 'Operation failed');

            return response()->json([
                'success' => $isSuccessful,
                'intent' => $intent,
                'executed' => true,
                'result' => $handlerResultData,
                'message' => $responseMessage,
                'image_data' => $imageData,
            ]);

        } catch (\Throwable $e) {
            Log::error('Intent Execution Error', [
                'intent' => $intent,
                'user_id' => $user->id ?? null,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to complete the operation. Please try again later.',
            ], 500);
        }
    }

    public function getWalletBalance(Request $request)
    {
        $user = $request->user();
        $wallet = $user->wallet;

        return response()->json([
            'success' => true,
            'message' => 'Wallet balance retrieved successfully',
            'data' => [
                'balance' => $wallet->amount,
                'locked_amount' => $wallet->locked_amount,
                'status' => $wallet->status,
                'has_exceeded_limit' => $wallet->has_exceeded_limit,
            ]
        ]);
    }

    /**
     * Resolve FormRequest from container
     */
    private function resolveRequest(string $requestClass, array $payload, $user, $controller, $method): FormRequest
    {
        // Create a new Illuminate Request with only our payload
        $baseRequest = new \Illuminate\Http\Request();
        $baseRequest->replace($payload);

        // 🔥 Use our proxy class instead of the original
        $request = $requestClass::createFrom($baseRequest);
        $request->setContainer(app());

        $request->setUserResolver(fn() => $user);

        $route = new \Illuminate\Routing\Route('POST', '_internal_ai_assist', [
            'uses' => $controller . '@' . $method,
            'controller' => $controller . '@' . $method,
        ]);
        $request->setRouteResolver(fn() => $route);

        Log::info('Request created', [
            'all' => $request->all(),
            'class' => get_class($request)
        ]);

        return $request;
    }
    /**
     * Generate a success message based on intent
     */
    private function getSuccessMessage(string $intent, array $params, array $result): string
    {
        return match($intent) {
            'buy_airtime' => sprintf(
                '✅ Successfully purchased ₦%s %s airtime for %s',
                number_format($params['amount'] ?? 0),
                strtoupper($params['product_code'] ?? ''),
                $params['phone_number'] ?? ''
            ),
            'buy_electricity' => sprintf(
                '✅ Successfully paid ₦%s for %s electricity (Meter: %s)',
                number_format($params['amount'] ?? 0),
                strtoupper($params['disco'] ?? ''),
                $params['meter_number'] ?? ''
            ),
            'bank_transfer' => sprintf(
                '✅ Successfully transferred ₦%s to %s',
                number_format($params['amount'] ?? 0),
                $params['account_number'] ?? ''
            ),
            'create_virtual_card' => '✅ Virtual card created successfully',
            'wallet_fund' => sprintf(
                '✅ Successfully funded wallet with ₦%s',
                number_format($params['amount'] ?? 0)
            ),
            'get_wallet_balance' => sprintf(
                'Your wallet balance is ₦%s',
                number_format($result['data']['balance'] ?? 0)
            ),
            default => '✅ Operation completed successfully'
        };
    }
}
