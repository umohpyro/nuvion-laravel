<?php

namespace App;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nuvion\Client;

/**
 * One visitor's sandbox, for eight hours: their key (sealed), their accounts, their own database and activity log.
 * The package is unchanged; this only points its config and database at the visitor before it is used.
 */
final class Workspace
{
    public const HOURS = 8;

    private const HOOK_NAME = 'Nuvion for Laravel example';

    /** @param array<string, mixed> $data */
    private function __construct(public readonly string $id, public array $data) {}

    public static function find(?string $id): ?self
    {
        if ($id === null || ! preg_match('/^[a-z0-9]{32}$/', $id) || ! is_file($file = self::path($id, 'json'))) {
            return null;
        }
        $data = json_decode(Crypt::decryptString((string) file_get_contents($file)), true);
        if ($data['expires'] < time()) {
            (new self($id, $data))->forget();

            return null;
        }

        return new self($id, $data);
    }

    /** Checks the key against the sandbox, picks its accounts and registers a webhook back to this app. */
    public static function connect(#[\SensitiveParameter] string $key): self
    {
        self::sweep();
        $client = new Client(['api_key' => $key, 'environment' => 'sandbox']);

        $gbp = [];
        foreach ($client->accounts->all(['limit' => 100]) as $account) {
            if (($account['currency'] ?? '') === 'GBP' && ($account['status'] ?? '') === 'active') {
                $gbp[] = $account;
            }
        }
        if ($gbp === []) {
            throw new \RuntimeException('This sandbox has no active GBP account. Create one in Nuvion, then connect again.');
        }
        // The account that receives is the first one; the one that can play the payer is another with money in it.
        $receiving = $gbp[0];
        $payer = null;
        foreach (array_slice($gbp, 1) as $account) {
            if ((int) ($account['balance']['available'] ?? 0) >= 1000) {
                $payer = $account['id'];
                break;
            }
        }

        $id = Str::lower(Str::random(32));
        $data = [
            'key' => $key,
            'account' => $receiving['id'],
            'name' => $receiving['display_name'] ?? 'GBP account',
            'payer' => $payer,
            'hook' => null,
            'secret' => null,
            'expires' => time() + self::HOURS * 3600,
        ];
        try {
            $hook = $client->webhooks->create([
                'url' => url("/hooks/$id"),
                'description' => self::HOOK_NAME,
                'expires_in' => 2_592_000,
                'enabled_events' => ['all' => true],
            ]);
            $data['hook'] = $hook['id'] ?? null;
            $data['secret'] = $hook['secret'] ?? null;
        } catch (\Throwable $e) {
            report($e); // Some keys cannot manage webhooks. Everything else still works, by checking.
        }

        $workspace = new self($id, $data);
        $workspace->save();
        touch(self::path($id, 'sqlite'));
        $workspace->apply();
        Artisan::call('migrate', ['--force' => true]);
        $workspace->log('Connected', $data['hook'] ? 'Webhook registered on your sandbox' : 'No webhook: payments are checked while this page is open');

        return $workspace;
    }

    public function apply(): void
    {
        config([
            'nuvion.api_key' => $this->data['key'],
            'nuvion.environment' => 'sandbox',
            'nuvion.webhook_secret' => $this->data['secret'],
            'nuvion.accounts' => ['GBP' => $this->data['account']],
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => self::path($this->id, 'sqlite'),
        ]);
        DB::purge('sqlite');
        app()->instance(self::class, $this);
    }

    public function save(): void
    {
        file_put_contents(self::path($this->id, 'json'), Crypt::encryptString((string) json_encode($this->data)));
    }

    public function log(string $title, string $detail = ''): void
    {
        file_put_contents(self::path($this->id, 'log'), json_encode([time(), $title, $detail])."\n", FILE_APPEND | LOCK_EX);
    }

    /** @return list<array{0: int, 1: string, 2: string}> newest first */
    public function activity(): array
    {
        $file = self::path($this->id, 'log');
        $lines = is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [];

        return array_map(fn (string $line) => json_decode($line, true), array_reverse(array_slice($lines, -30)));
    }

    public function forget(): void
    {
        if ($this->data['hook'] !== null) {
            rescue(fn () => (new Client(['api_key' => $this->data['key'], 'environment' => 'sandbox']))->webhooks->delete($this->data['hook']));
        }
        DB::purge('sqlite');
        foreach (['json', 'sqlite', 'log'] as $type) {
            @unlink(self::path($this->id, $type));
        }
    }

    /** Removes expired workspaces, and their webhooks, whenever someone new connects. */
    private static function sweep(): void
    {
        foreach (glob(self::path('*', 'json')) ?: [] as $file) {
            rescue(fn () => self::find(basename($file, '.json')));
        }
    }

    private static function path(string $id, string $type): string
    {
        return storage_path("app/workspaces/$id.$type");
    }
}
