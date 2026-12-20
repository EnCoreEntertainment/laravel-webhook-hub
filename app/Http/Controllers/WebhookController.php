<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\AcceptInboundWebhook;
use App\Models\WebhookSource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use JsonException;
use stdClass;

class WebhookController extends Controller
{
    public function __invoke(Request $request, AcceptInboundWebhook $accept): JsonResponse
    {
        $source = $request->attributes->get('webhook_source');

        if (! $source instanceof WebhookSource) {
            return response()->json(['message' => 'Webhook source not found.'], 404);
        }

        $rawBody = $request->getContent();
        $maxBytes = max(1, (int) config('webhook-hub.inbound.max_body_bytes', 262144));

        if (strlen($rawBody) > $maxBytes) {
            return response()->json(['message' => 'Payload too large.'], 413);
        }

        try {
            $decodedObject = json_decode($rawBody, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return response()->json(['message' => 'Invalid JSON body.'], 400);
        }

        if (! $decodedObject instanceof stdClass) {
            return response()->json([
                'message' => 'The payload must be a JSON object.',
                'errors' => ['payload' => ['The payload must be a JSON object.']],
            ], 422);
        }

        $payload = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($payload)) {
            return response()->json([
                'message' => 'The payload must be a JSON object.',
                'errors' => ['payload' => ['The payload must be a JSON object.']],
            ], 422);
        }

        $validator = Validator::make($payload, [
            'external_id' => ['required', 'string', 'max:128'],
            'type' => ['required', 'string', 'max:255'],
            'data' => ['present', 'array'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        if (! property_exists($decodedObject, 'data') || ! $decodedObject->data instanceof stdClass) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => ['data' => ['The data field must be an object.']],
            ], 422);
        }

        $requestId = $request->attributes->get('request_id');
        $requestId = is_string($requestId) ? $requestId : null;

        $result = $accept->handle($source, $payload, strlen($rawBody), $requestId);
        $event = $result['event'];

        if ($result['status'] === 'duplicate') {
            return response()->json(['status' => 'duplicate'], 200);
        }

        return response()->json([
            'status' => 'accepted',
            'event_id' => $event !== null ? (string) $event->id : null,
        ], 202);
    }
}
