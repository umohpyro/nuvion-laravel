<?php

declare(strict_types=1);

namespace Nuvion\Laravel\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Nuvion\Exception\SignatureVerificationException;
use Nuvion\Laravel\Events\WebhookReceived;
use Nuvion\Laravel\Payments;
use Nuvion\Webhook;
use Throwable;

/** Checks Nuvion's signature, then reads the record from Nuvion: the body settles nothing. */
final class WebhookController
{
    public function __invoke(Request $request): JsonResponse
    {
        $secret = config('nuvion.webhook_secret');
        if (! is_string($secret) || $secret === '') {
            return new JsonResponse(['error' => 'No webhook secret is set'], 503);
        }
        $body = $request->getContent();
        try {
            $event = Webhook::constructEvent($body, [
                'x-nuvion-event-timestamp' => (string) $request->header('x-nuvion-event-timestamp'),
                'x-nuvion-event-signature' => (string) $request->header('x-nuvion-event-signature'),
            ], $secret);
        } catch (SignatureVerificationException) {
            return new JsonResponse(['error' => 'Invalid signature'], 400);
        }

        // Webhooks carry no event id, so the same body again is the same event.
        $seen = 'nuvion:webhook:'.hash('sha256', $body);
        if (Cache::add($seen, true, now()->addDay())) {
            try {
                event(new WebhookReceived($event));
            } catch (Throwable $e) {
                Cache::forget($seen); // let Nuvion's retry deliver it again

                throw $e;
            }
        }

        // Settling reads from Nuvion, so it runs after the reply; `nuvion:scan` catches whatever it misses.
        $name = (string) ($event['event'] ?? '');
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        if ($name === 'funding_sessions.updated') {
            $id = (string) ($data['funding_session_id'] ?? $data['id'] ?? '');
            app()->terminating(fn () => rescue(fn () => app(Payments::class)->confirmSession($id)));
        } elseif ($name === 'inflows.completed') {
            app()->terminating(fn () => rescue(fn () => app(Payments::class)->matchDeposits()));
        }

        return new JsonResponse(['received' => true]);
    }
}
