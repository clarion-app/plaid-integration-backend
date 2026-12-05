<?php

namespace Tests\RealDatabase\Concerns;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Support\KeyFingerprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Links and forked processes for the real-engine health tests.
 *
 * For a RealDatabaseTestCase. Children reconnect on their own connections,
 * keep the inherited PDO handles alive and end with SIGKILL, so neither the
 * harness's teardown nor a PDO destructor runs in them.
 */
trait MakesHealthLinks
{
    private const SECRET_PREFIX = 'access-sandbox-SENTINEL-137-';
    private const CHILD_TIMEOUT_SECONDS = 90;

    /** PDO handles a child must keep alive (never closed in a child). */
    private static array $inherited = [];

    protected string $userId = '';

    protected function ownerWithKeys(): string
    {
        $this->userId = (string) Str::uuid();

        $credential = new PlaidCredential();
        $credential->forceFill([
            'user_id'           => $this->userId,
            'environment'       => 'sandbox',
            'client_id'         => 'SENTINEL-CLIENT-ID-137',
            'secret'            => 'SENTINEL-PLAID-SECRET-137',
            'key_fingerprint'   => KeyFingerprint::of('sandbox', 'SENTINEL-CLIENT-ID-137'),
            'secret_updated_at' => Carbon::now(),
        ])->save();

        return $this->userId;
    }

    /** A live, active link with its secret and sync state, never health-checked. */
    protected function makeLink(string $key, ?string $institutionId): string
    {
        $credential = PlaidCredential::where('user_id', $this->userId)->sole();

        $item = new PlaidItem();
        $item->user_id = $this->userId;
        $item->plaid_item_id = 'item-'.$key;
        $item->institution_id = $institutionId;
        $item->institution_name = 'Fixture Bank '.$key;
        $item->key_fingerprint = KeyFingerprint::forCredential($credential);
        $item->save();

        $secret = new PlaidItemSecret();
        $secret->plaid_item_id = $item->id;
        $secret->user_id = $this->userId;
        $secret->access_token = self::SECRET_PREFIX.$key;
        $secret->save();

        $state = new PlaidItemSyncState();
        $state->plaid_item_id = $item->id;
        $state->user_id = $this->userId;
        $state->status = PlaidItemSyncState::STATUS_ACTIVE;
        $state->detail_backfill = 'done';
        $state->last_success_at = Carbon::now()->subMinutes(5);
        $state->cursor = 'cursor-'.$key;
        $state->save();

        return (string) $item->id;
    }

    /** Append one line to a file shared by every process. */
    protected static function logLine(string $path, string $line): void
    {
        file_put_contents($path, $line."\n", FILE_APPEND | LOCK_EX);
    }

    /** @return list<string> */
    protected static function readLines(string $path): array
    {
        clearstatcache(true, $path);

        return is_file($path) ? (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
    }

    /**
     * Answer /item/get and /institutions/get_by_id for every process and log
     * "item|<key>" / "institution|<id>" to $log as each call arrives.
     *
     * @param null|callable(array): (array|\Throwable) $item answers an /item/get body
     * @param null|callable(array): (array|\Throwable) $institution answers an institution body
     */
    protected function scriptCountingPlaid(string $log, ?callable $item = null, ?callable $institution = null): ScriptedPlaidTransport
    {
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/item/get', function (RequestInterface $request) use ($log, $item) {
            $body = json_decode((string) $request->getBody(), true) ?? [];
            self::logLine($log, 'item|'.($body['access_token'] ?? ''));

            return $item !== null ? $item($body) : \Tests\Support\Fixtures\PlaidResponses::itemGet(null, null, null, 'ins_a');
        });
        $plaid->routeAlways('/institutions/get_by_id', function (RequestInterface $request) use ($log, $institution) {
            $body = json_decode((string) $request->getBody(), true) ?? [];
            self::logLine($log, 'institution|'.($body['institution_id'] ?? ''));

            return $institution !== null ? $institution($body) : \Tests\Support\Fixtures\PlaidResponses::institution((string) ($body['institution_id'] ?? 'ins_a'));
        });

        return $plaid;
    }

    protected function tempDir(string $prefix): string
    {
        $dir = sys_get_temp_dir().'/'.$prefix.'-'.bin2hex(random_bytes(4));
        mkdir($dir);

        return $dir;
    }

    protected function removeDir(string $dir): void
    {
        array_map('unlink', glob("{$dir}/*") ?: []);
        @rmdir($dir);
    }

    /** Keep the inherited PDO handles alive and give this process its own connections. */
    private static function detachConnections(): void
    {
        foreach (DB::getConnections() as $connection) {
            self::$inherited[] = $connection->getRawPdo();
            self::$inherited[] = $connection->getRawReadPdo();
        }
        foreach (array_keys(DB::getConnections()) as $name) {
            DB::reconnect($name);
        }
    }

    /**
     * Fork a child that runs $work on its own connections and writes its
     * result to "{$dir}/{$role}.json". Returns the child's pid.
     *
     * @param callable(): mixed $work
     */
    protected function forkChild(string $dir, string $role, callable $work): int
    {
        $pid = pcntl_fork();
        if ($pid === -1) {
            $this->fail('fork failed');
        }
        if ($pid > 0) {
            return $pid;
        }

        $result = ['ok' => false, 'error' => 'did not finish'];
        try {
            self::detachConnections();
            $result = ['ok' => true, 'value' => $work()];
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'error' => get_class($e).': '.strtok($e->getMessage(), "\n")];
        }

        file_put_contents("{$dir}/{$role}.json", json_encode($result));
        posix_kill(posix_getpid(), SIGKILL);
        exit(1); // unreachable
    }

    /** In a child: say "ready" and wait (bounded) for the parent's "go". */
    protected static function awaitGo(string $dir, string $role): void
    {
        touch("{$dir}/ready-{$role}");
        $deadline = microtime(true) + self::CHILD_TIMEOUT_SECONDS / 2;
        while (!is_file("{$dir}/go") && microtime(true) < $deadline) {
            usleep(5_000);
        }
    }

    /** In the parent: wait until every role is ready, then release them together. */
    protected function releaseWhenReady(string $dir, array $roles): void
    {
        $deadline = microtime(true) + self::CHILD_TIMEOUT_SECONDS / 2;
        while (microtime(true) < $deadline) {
            $ready = array_filter($roles, fn (string $role) => is_file("{$dir}/ready-{$role}"));
            if (count($ready) === count($roles)) {
                break;
            }
            usleep(5_000);
        }
        touch("{$dir}/go");
    }

    /** @param array<string, int> $pids */
    protected function waitForChildren(array $pids): void
    {
        $deadline = microtime(true) + self::CHILD_TIMEOUT_SECONDS;
        $pending = $pids;
        while ($pending !== [] && microtime(true) < $deadline) {
            foreach ($pending as $role => $pid) {
                if (pcntl_waitpid($pid, $status, WNOHANG) !== 0) {
                    unset($pending[$role]);
                }
            }
            usleep(20_000);
        }
        foreach ($pending as $pid) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
        }
    }

    /** @return array{ok: bool, value?: mixed, error?: string}|null */
    protected function childResult(string $dir, string $role): ?array
    {
        $path = "{$dir}/{$role}.json";

        return is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    }
}
