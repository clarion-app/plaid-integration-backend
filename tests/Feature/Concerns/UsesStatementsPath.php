<?php

namespace Tests\Feature\Concerns;

/**
 * A fresh statements directory per test, under the system temporary
 * directory, removed after the test (modes restored first, because the store
 * keeps its directory 0700 and its files 0600). For the two base test classes.
 */
trait UsesStatementsPath
{
    /** The directory this test's statements_path points at. */
    protected string $statementsPath = '';

    protected function useFreshStatementsPath($app): void
    {
        $this->statementsPath = sys_get_temp_dir().'/plaid-statements-test-'.bin2hex(random_bytes(8));
        $app['config']->set('plaid-integration.statements_path', $this->statementsPath);
    }

    protected function removeStatementsPath(): void
    {
        if ($this->statementsPath === '' || !str_contains($this->statementsPath, '/plaid-statements-test-')) {
            return;
        }

        $this->removeTree($this->statementsPath);
        $this->statementsPath = '';
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }

        @chmod($path, 0700);
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeTree($path.'/'.$entry);
            }
        }
        @rmdir($path);
    }
}
