<?php

namespace Tests\Support;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Assert;

/**
 * Reads the JSON files in tests/Fixtures/upgrade/: what the Laravel 11 line
 * of this package generated, published, answered and stored, captured once by
 * tests/Fixtures/upgrade/GenerateUpgradeFixtures.php so a later framework line
 * can be compared with it.
 *
 * The files are read-only to tests. Nothing here writes.
 */
final class UpgradeFixtures
{
    /** The frozen now() the fixtures were captured under. */
    public const CAPTURE_INSTANT = '2026-12-23 12:34:56';

    public const CAPTURE_TIMEZONE = 'UTC';

    /**
     * The application key the fixtures' encrypted values were made with. A
     * fixed key, so a later framework line can be shown to decrypt them.
     */
    public const APP_KEY = 'base64:cGxhaWQtYmFja2VuZC11cGdyYWRlLWZpeHR1cmUtayE=';

    /** @var array<string, array<string, mixed>> */
    private static array $loaded = [];

    public static function directory(): string
    {
        return dirname(__DIR__).'/Fixtures/upgrade';
    }

    public static function path(string $file): string
    {
        return self::directory().'/'.$file;
    }

    /**
     * One fixture file, decoded. Fails the test, naming the path, when the
     * file is missing or is not a JSON object.
     *
     * @return array<string, mixed>
     */
    public static function load(string $file): array
    {
        if (isset(self::$loaded[$file])) {
            return self::$loaded[$file];
        }

        $path = self::path($file);
        if (!is_file($path)) {
            Assert::fail("Upgrade fixture {$path} is missing. It is captured on the Laravel 11 harness only, by running tests/Fixtures/upgrade/GenerateUpgradeFixtures.php by path with --filter naming its method.");
        }

        try {
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            Assert::fail("Upgrade fixture {$path} is not valid JSON: {$e->getMessage()}");
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            Assert::fail("Upgrade fixture {$path} is not a JSON object.");
        }

        return self::$loaded[$file] = $decoded;
    }

    /** The capture instant as a Carbon, in UTC. */
    public static function captureInstant(): Carbon
    {
        return Carbon::parse(self::CAPTURE_INSTANT, self::CAPTURE_TIMEZONE);
    }

    /**
     * Sets the fixtures' app.key. Call it in a getEnvironmentSetUp() override,
     * after parent::getEnvironmentSetUp($app): the base TestCase sets a random
     * key there, and testbench runs defineEnvironment() before it, so a key
     * set anywhere earlier is overwritten.
     */
    public static function useAppKey(Application $app): void
    {
        $app['config']->set('app.key', self::APP_KEY);
    }

    /**
     * Sets a new app.key with the fixtures' key in app.previous_keys, the way
     * a node rotates its key. Same placement rule as useAppKey().
     */
    public static function useRotatedAppKey(Application $app, string $newKey): void
    {
        $app['config']->set('app.key', $newKey);
        $app['config']->set('app.previous_keys', [self::APP_KEY]);
    }
}
