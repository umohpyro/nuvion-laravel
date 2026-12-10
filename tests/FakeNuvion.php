<?php

declare(strict_types=1);

namespace Nuvion\Laravel\Tests;

use Nuvion\Transport\Response;
use Nuvion\Transport\Transport;

/** Nuvion behind the SDK's transport: sessions and deposits are plain arrays a test can change. */
final class FakeNuvion implements Transport
{
    /** @var array<string, array<string, mixed>> */
    public array $sessions = [];

    /** @var list<array<string, mixed>> */
    public array $deposits = [];

    /** @var list<array<string, mixed>> */
    public array $details = [];

    /** @var list<string> "METHOD /path" of every request */
    public array $requests = [];

    public bool $failNextCreate = false;

    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): Response
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $this->requests[] = "$method $path";

        if ($method === 'POST' && $path === '/funding-sessions') {
            if ($this->failNextCreate) {
                $this->failNextCreate = false;

                return $this->json(500, []);
            }
            $params = json_decode((string) $body, true);
            $id = 'ses-'.(count($this->sessions) + 1);

            return $this->ok($this->sessions[$id] = $params + ['id' => $id, 'status' => 'awaiting_user', 'checkout_url' => "https://pay.example/$id"]);
        }
        if (str_starts_with($path, '/funding-sessions/')) {
            $session = $this->sessions[basename($path)] ?? null;

            return $session === null ? $this->json(404, []) : $this->ok($session);
        }
        if ($path === '/transfers') {
            return $this->ok(['data' => $this->deposits]);
        }
        if ($path === '/account-details') {
            return $this->ok($method === 'GET' ? ['data' => $this->details] : []);
        }

        return $this->json(404, []);
    }

    /** @param array<string, mixed> $data */
    private function ok(array $data): Response
    {
        return $this->json(200, ['data' => $data]);
    }

    /** @param array<string, mixed> $json */
    private function json(int $status, array $json): Response
    {
        return new Response($status, [], (string) json_encode($json));
    }
}
