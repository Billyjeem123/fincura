<?php

namespace App\Http\Controllers\v1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\v1\Webhook\NombaWebhookController;
use App\Http\Controllers\v1\Webhook\SafeHavenWebhookController;
use App\Models\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class PaymentWebhookAdminController extends Controller
{
    public function index(Request $request)
    {
        $activeTab = $request->get('status', 'all');

        $query = DB::table('payment_webhook_events');

        $stats = [
            'total'        => (clone $query)->count(),
            'processed'    => (clone $query)->where('status', 'processed')->count(),
            'received'     => (clone $query)->where('status', 'received')->count(),
            'needs_review' => (clone $query)->where('status', 'needs_review')->count(),
            'failed'       => (clone $query)->where('status', 'failed')->count(),
            'dead'         => (clone $query)->where('status', 'dead')->count(),
        ];

        return view('dashboard.webhooks.payment', [
            'page_title' => 'Payment Webhook Monitoring',
            'active_tab' => $activeTab,
            'stats'      => $stats,
        ]);
    }

    public function eventsData(Request $request): JsonResponse
    {
        $status = $request->get('status', 'all');

        $query = DB::table('payment_webhook_events')->latest('id');

        if (in_array($status, ['processed', 'received', 'needs_review', 'failed', 'dead'], true)) {
            $query->where('status', $status);
        }

        $events = $query->get();

        $formatted = $events->map(function ($item) {
            $badgeClass = match ($item->status) {
                'processed'    => 'bg-success',
                'received'     => 'bg-info text-white',
                'needs_review' => 'bg-warning text-dark',
                'failed'       => 'bg-danger',
                'dead'         => 'bg-dark text-white',
                default        => 'bg-secondary'
            };

            $decodedPayload = json_decode($item->payload, true) ?: [];

            return [
                'id'         => $item->id,
                'provider'   => '<span class="badge bg-primary text-uppercase">' . e($item->provider) . '</span>',
                'reference'  => '<code>' . e($item->reference ?? 'N/A') . '</code>',
                'event_type' => '<span class="fw-semibold text-dark">' . e($item->event_type) . '</span>',
                'status'     => '<span class="badge ' . $badgeClass . '">' . strtoupper(str_replace('_', ' ', $item->status)) . '</span>',
                'attempts'   => '<span class="badge bg-light text-dark border">' . $item->attempts . '</span>',
                'error'      => $item->last_error ? '<small class="text-danger font-monospace">' . e(mb_strimwidth($item->last_error, 0, 50, '...')) . '</small>' : '<span class="text-muted">None</span>',
                'created_at' => $item->created_at ? \Carbon\Carbon::parse($item->created_at)->format('Y-m-d H:i:s') : 'N/A',
                'raw_payload' => [
                    'id'              => $item->id,
                    'provider'        => $item->provider,
                    'event_key'       => $item->event_key,
                    'event_type'      => $item->event_type,
                    'reference'       => $item->reference,
                    'request_id'      => $item->request_id,
                    'status'          => $item->status,
                    'result'          => $item->result,
                    'attempts'        => $item->attempts,
                    'last_error'      => $item->last_error,
                    'last_attempt_at' => $item->last_attempt_at ? \Carbon\Carbon::parse($item->last_attempt_at)->format('Y-m-d H:i:s') : null,
                    'next_retry_at'   => $item->next_retry_at ? \Carbon\Carbon::parse($item->next_retry_at)->format('Y-m-d H:i:s') : null,
                    'processed_at'    => $item->processed_at ? \Carbon\Carbon::parse($item->processed_at)->format('Y-m-d H:i:s') : null,
                    'created_at'      => $item->created_at ? \Carbon\Carbon::parse($item->created_at)->format('Y-m-d H:i:s') : null,
                    'payload'         => $decodedPayload,
                ]
            ];
        });

        return response()->json(['data' => $formatted]);
    }

    public function replay(Request $request, int $id): JsonResponse
    {
        try {
            $event = DB::table('payment_webhook_events')->where('id', $id)->first();

            if (! $event) {
                return response()->json([
                    'status' => false,
                    'message' => 'Event record not found'
                ], 404);
            }

            $provider = strtolower($event->provider);
            $result = null;

            switch ($provider) {
                case 'nomba':
                    $nomba = app(NombaWebhookController::class);
                    $result = $nomba->replayEvent($id);
                    break;

                case 'safehaven':
                    $safehaven = app(SafeHavenWebhookController::class);
                    $result = $safehaven->replayEvent($id);
                    break;

                default:
                    return response()->json([
                        'status' => false,
                        'message' => "Replay handler for provider [{$event->provider}] not configured."
                    ], 422);
            }

            return response()->json([
                'status'  => true,
                'message' => ucfirst($provider) . ' event replay triggered successfully.',
                'result'  => $result,
            ]);

        } catch (Throwable $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Replay execution failed: ' . $e->getMessage()
            ], 500);
        }
    }
}
