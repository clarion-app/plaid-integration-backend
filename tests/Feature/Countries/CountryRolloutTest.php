<?php

namespace Tests\Feature\Countries;

use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\RecordsCountryBodies;
use Tests\TestCase;

/**
 * An installation that makes no country or language choice sends Plaid exactly
 * what it sent before the choice existed: every token and institution request
 * of every mode, with its keys in the same order. The recorded bodies in
 * tests/Support/Fixtures/countries/default-bodies.json were taken from the
 * code as it was before the choice existed and are never regenerated.
 */
class CountryRolloutTest extends TestCase
{
    use RecordsCountryBodies;

    #[Test]
    public function default_bodies_are_unchanged(): void
    {
        $path = __DIR__.'/../../Support/Fixtures/countries/default-bodies.json';
        $this->assertFileExists($path);
        $recorded = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($recorded);
        $this->assertNotEmpty($recorded, 'the fixture holds scenarios');

        $now = $this->recordDefaultBodies();

        $this->assertSame(array_keys($recorded), array_keys($now), 'the same scenarios in the same order');
        foreach ($recorded as $scenario => $bodies) {
            $this->assertSame($bodies, $now[$scenario], "scenario {$scenario}: the bodies Plaid received");
            foreach ($bodies as $n => $body) {
                $this->assertSame(array_keys($body), array_keys($now[$scenario][$n]), "scenario {$scenario}, call {$n}: key order");
            }
        }
        $this->assertSame(
            json_encode($recorded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            json_encode($now, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'the whole record, key order included',
        );
    }
}
