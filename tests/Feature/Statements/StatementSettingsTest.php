<?php

namespace Tests\Feature\Statements;

use ClarionApp\PlaidIntegration\PlaidIntegrationServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\HandlesStatementDocuments;
use Tests\TestCase;

/**
 * Where the documents may live (R6, G21, FR-025): a private directory the
 * store makes itself, never one that is served, and the extension the
 * encryption needs.
 */
class StatementSettingsTest extends TestCase
{
    use HandlesStatementDocuments;

    /** @var list<string> */
    private array $linksToRemove = [];

    protected function tearDown(): void
    {
        foreach ($this->linksToRemove as $link) {
            if (is_link($link)) {
                @unlink($link);
            }
        }
        $this->linksToRemove = [];

        parent::tearDown();
    }

    /** @return array<string, array{0: int}> */
    public static function umasks(): array
    {
        return ['0000' => [0000], '0022' => [0022], '0077' => [0077]];
    }

    #[DataProvider('umasks')]
    #[Test]
    public function the_store_directory_is_made_on_first_use_with_mode_0700_and_files_0600_whatever_the_umask(int $umask): void
    {
        $directory = (string) config('plaid-integration.statements_path');
        $this->assertDirectoryDoesNotExist($directory, 'premise: nothing exists before first use');
        $previous = umask($umask);

        try {
            $made = $this->statementStore()->directory();
            $sink = $this->newSink();
            $this->feedSink($sink, \Tests\Support\Fixtures\PlaidResponses::statementPdf(3000, 'mode'));
        } finally {
            umask($previous);
        }

        $this->assertSame($directory, $made);
        $this->assertDirectoryExists($directory);
        $this->assertSame(0700, fileperms($directory) & 0777, 'the directory is private');
        $files = $this->storedFileNames();
        $this->assertCount(1, $files, 'premise: one document was stored');
        $this->assertSame(0600, fileperms($directory.'/'.$files[0]) & 0777, 'the file is private');
    }

    #[Test]
    public function using_the_directory_twice_changes_nothing(): void
    {
        $first = $this->statementStore()->directory();
        $second = $this->statementStore()->directory();

        $this->assertSame($first, $second);
        $this->assertSame(0700, fileperms($first) & 0777);
    }

    /** @return array<string, array{0: string}> */
    public static function refusedPaths(): array
    {
        return [
            'relative'                                     => ['storage/statements'],
            'inside the public directory'                  => ['__PUBLIC__/statements'],
            'inside storage/app/public'                    => ['__STORAGE_PUBLIC__/statements'],
            'storage/app/public itself'                    => ['__STORAGE_PUBLIC__'],
            'reaching storage/app/public through ..'       => ['__STORAGE__/app/private/../public/statements'],
            'reaching the public directory through ..'     => ['__BASE__/storage/../public/statements'],
            'a symlink resolving into storage/app/public'  => ['__LINK_STORAGE_PUBLIC__/statements'],
            'a symlink resolving into the public directory' => ['__LINK_PUBLIC__/statements'],
        ];
    }

    #[DataProvider('refusedPaths')]
    #[Test]
    public function a_statements_path_that_is_served_or_relative_is_refused_at_boot_naming_the_key(string $path): void
    {
        $path = $this->resolve($path);
        config(['plaid-integration.statements_path' => $path]);
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('statements_path');

        $provider->boot();
    }

    #[Test]
    public function a_private_absolute_path_boots_and_the_sodium_secretstream_the_encryption_needs_exists(): void
    {
        $this->assertTrue(function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push'), 'premise: this PHP has the secretstream the guard looks for');
        config(['plaid-integration.statements_path' => sys_get_temp_dir().'/plaid-statements-test-'.bin2hex(random_bytes(4)).'/nested']);
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);

        $provider->boot();

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function a_link_that_points_away_from_the_served_directories_boots(): void
    {
        $target = sys_get_temp_dir().'/plaid-statements-test-'.bin2hex(random_bytes(4));
        mkdir($target, 0700, true);
        $link = sys_get_temp_dir().'/plaid-statements-test-link-'.bin2hex(random_bytes(4));
        symlink($target, $link);
        $this->linksToRemove[] = $link;
        $this->linksToRemove[] = $target;
        config(['plaid-integration.statements_path' => $link.'/store']);
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);

        try {
            $provider->boot();
            $this->addToAssertionCount(1);
        } finally {
            @rmdir($target);
        }
    }

    #[Test]
    public function the_shipped_default_resolves_to_storage_app_plaid_statements(): void
    {
        $shipped = require dirname(__DIR__, 3).'/config/plaid-integration.php';

        $this->assertArrayHasKey('statements_path', $shipped);
        $this->assertSame(storage_path('app/plaid-statements'), $shipped['statements_path']);

        config(['plaid-integration.statements_path' => $shipped['statements_path']]);
        $this->app->getProvider(PlaidIntegrationServiceProvider::class)->boot();
        $this->addToAssertionCount(1);
    }

    private function resolve(string $path): string
    {
        $storagePublic = storage_path('app/public');
        $public = public_path();

        if (str_contains($path, '__LINK_')) {
            $target = str_contains($path, '__LINK_PUBLIC__') ? $public : $storagePublic;
            $this->assertDirectoryExists($target, 'premise: the directory the link points into exists');
            $link = sys_get_temp_dir().'/plaid-statements-test-link-'.bin2hex(random_bytes(4));
            $this->assertTrue(symlink($target, $link), 'premise: the link was made');
            $this->linksToRemove[] = $link;

            return str_replace(['__LINK_PUBLIC__', '__LINK_STORAGE_PUBLIC__'], $link, $path);
        }

        return str_replace(
            ['__STORAGE_PUBLIC__', '__STORAGE__', '__PUBLIC__', '__BASE__'],
            [$storagePublic, storage_path(), $public, dirname(storage_path())],
            $path,
        );
    }
}
