<?php

namespace Tests\Unit\Upgrade;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\SourceClassScan;

/**
 * Every class, interface, trait and enum under src/ loads on the framework
 * line the tests run on. A method whose signature no longer matches the
 * framework class or interface it overrides or implements is a fatal error
 * when its class loads, whether or not any test uses that class.
 *
 * The files are found by name only, one data set per file, so a file added
 * later is covered without changing this test. The host application's
 * App\Http\Controllers\Controller is stubbed as the package's test case stubs
 * it.
 *
 * A fatal error ends the process that loads the class, so the classes are
 * first loaded in a separate PHP process, which reports each class it loads
 * and is started again after the one it died on. A file that ended that
 * process fails its own data set with PHP's message and is never loaded here;
 * every other file is then loaded in this process too.
 */
class EverySourceClassLoadsTest extends TestCase
{
    use SourceClassScan;

    /** @var array{fatal: array<class-string, string>, loaded: list<class-string>}|null */
    private static ?array $childRun = null;

    private const LOADER = <<<'PHP'
        require $argv[1];
        if (!class_exists('App\Http\Controllers\Controller')) {
            eval('namespace App\Http\Controllers { class Controller { } }');
        }
        foreach (json_decode(stream_get_contents(STDIN), true) as $class) {
            fwrite(STDOUT, "loading {$class}\n");
            $loaded = class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class);
            fwrite(STDOUT, ($loaded ? 'loaded' : 'missing')." {$class}\n");
        }
        PHP;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::stubHostController();
    }

    /** @return array<string, array{0: string}> */
    public static function sourceFiles(): array
    {
        $sets = [];
        foreach (self::sourceClassFiles() as $relative => $class) {
            $sets[$relative] = [$class];
        }

        return $sets;
    }

    #[Test]
    #[DataProvider('sourceFiles')]
    public function the_file_loads_as_the_class_it_is_named_after(string $class): void
    {
        $fatal = self::childRun()['fatal'];
        $this->assertArrayNotHasKey($class, $fatal, "{$class} loads without a fatal error: ".($fatal[$class] ?? ''));
        $this->assertContains($class, self::childRun()['loaded'], "{$class} loads in a fresh process");

        $this->assertTrue(
            class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class),
            "{$class} loads",
        );
    }

    #[Test]
    public function as_many_classes_load_as_the_scan_found_files(): void
    {
        $files = self::sourceClassFiles();
        $this->assertNotEmpty($files, 'fixture sanity: the scan found class files under src/');

        $loaded = self::childRun()['loaded'];
        $this->assertSame([], array_values(array_diff($files, $loaded)), 'every file the scan found loaded in a fresh process');
        $this->assertSame(count($files), count($loaded), 'as many classes loaded as the scan found files, each once');
        $this->assertSame(count($files), count(self::sourceFiles()), 'one data set per file found');
    }

    /**
     * Loads every source class in a separate process, starting again after
     * each class that ends it.
     *
     * @return array{fatal: array<class-string, string>, loaded: list<class-string>}
     */
    private static function childRun(): array
    {
        if (self::$childRun !== null) {
            return self::$childRun;
        }

        $fatal = [];
        $loaded = [];
        $remaining = array_values(self::sourceClassFiles());
        while ($remaining !== []) {
            $process = new Process(
                [PHP_BINARY, '-d', 'display_errors=stdout', '-d', 'log_errors=0', '-d', 'error_reporting='.E_ALL, '-r', self::LOADER, dirname(__DIR__, 3).'/vendor/autoload.php'],
                null,
                null,
                json_encode($remaining, JSON_THROW_ON_ERROR),
                120,
            );
            $process->run();
            $output = $process->getOutput();

            // The class being loaded when the process ended, if any.
            $loading = null;
            foreach (explode("\n", $output) as $line) {
                if (str_starts_with($line, 'loading ')) {
                    $loading = substr($line, 8);
                } elseif (str_starts_with($line, 'loaded ')) {
                    $loaded[] = substr($line, 7);
                    $loading = null;
                } elseif (str_starts_with($line, 'missing ')) {
                    $loading = null;
                }
            }

            if ($process->isSuccessful()) {
                break;
            }
            if ($loading === null) {
                $fatal[$remaining[0]] = 'the loading process failed before any class: '.trim($output.$process->getErrorOutput());
                $loading = $remaining[0];
            } else {
                $after = substr($output, (int) strrpos($output, "loading {$loading}\n") + strlen("loading {$loading}\n"));
                $fatal[$loading] = trim($after.$process->getErrorOutput());
            }

            $index = array_search($loading, $remaining, true);
            $remaining = array_slice($remaining, $index + 1);
        }

        return self::$childRun = ['fatal' => $fatal, 'loaded' => $loaded];
    }
}
