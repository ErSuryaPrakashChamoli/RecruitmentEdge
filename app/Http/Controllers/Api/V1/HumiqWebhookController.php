<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Integrations\Humiq\HumiqWebhookReceiver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A tenant's HumIQ webhook endpoint — authenticated by HumIQ's signature, not a credential; the tenant
 * is the connection's (found by the public key in the URL).
 */
class HumiqWebhookController extends Controller
{
    public function __invoke(Request $request, string $publicKey, HumiqWebhookReceiver $receiver): JsonResponse
    {
        return $receiver->receive($request, $publicKey);
    }
}
