<?php

namespace Tests\Feature\Countries;

use PHPUnit\Framework\Attributes\DataProvider;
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

    /** @return array<string, array{0: mixed}> every way the administrator can leave the country choice at its default */
    public static function defaultForms(): array
    {
        return [
            'the key missing'        => ['<missing>'],
            'null'                   => [null],
            'an empty string'        => [''],
            'only separators'        => [' , '],
            'an empty list'          => [[]],
            'US'                     => ['US'],
            'a lower-case list of US' => [['us']],
        ];
    }

    #[DataProvider('defaultForms')]
    #[Test]
    public function every_form_of_the_default_setting_sends_the_recorded_bodies_in_every_mode(mixed $form): void
    {
        if ($form === '<missing>') {
            $all = config('plaid-integration');
            $this->assertArrayHasKey('country_codes', $all, 'premise: the key is there to remove');
            unset($all['country_codes']);
            config(['plaid-integration' => $all]);
            $this->assertArrayNotHasKey('country_codes', config('plaid-integration'));
        } else {
            config(['plaid-integration.country_codes' => $form]);
        }

        $recorded = json_decode((string) file_get_contents(__DIR__.'/../../Support/Fixtures/countries/default-bodies.json'), true);
        $this->assertIsArray($recorded);
        $now = $this->recordDefaultBodies();

        $this->assertSame(
            json_encode($recorded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            json_encode($now, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'the bodies Plaid received, key order included',
        );

        // Asserted per mode as well, from what the stand-in received: the US and English, and nothing else.
        $modes = ['new link' => 'new_link_', 'repair' => 'repair', 'accounts' => 'accounts', 'consent' => 'consent_', 'institution check' => 'institution_check'];
        foreach ($modes as $mode => $prefix) {
            $scenarios = array_filter(array_keys($now), fn (string $name) => str_starts_with($name, $prefix));
            $this->assertNotSame([], $scenarios, "premise: scenarios of the {$mode} mode were recorded");
            foreach ($scenarios as $name) {
                foreach ($now[$name] as $n => $body) {
                    $this->assertArrayHasKey('country_codes', $body, "{$name} call {$n}");
                    $this->assertSame(['US'], $body['country_codes'], "{$mode}: {$name} call {$n} asks for the US");
                    if ($mode === 'institution check') {
                        $this->assertArrayNotHasKey('language', $body, 'the institution lookup carries no language');
                    } else {
                        $this->assertArrayHasKey('language', $body, "{$name} call {$n}");
                        $this->assertSame('en', $body['language'], "{$mode}: {$name} call {$n} is in English");
                    }
                }
            }
        }
    }
}
