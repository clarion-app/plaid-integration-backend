<?php

namespace Tests\Feature\Upgrade;

use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ReplicatedPayloadsFixture;
use Tests\Support\UpgradeFixtures;
use Tests\TestCase;

/**
 * A row saved through Eloquent publishes exactly the payload the Laravel 11
 * line published for it: the same stream, key and JSON text, byte for byte
 * (key order, number and string forms, dates cut to seconds). Other nodes
 * apply that text as it is, so any difference is a replication change.
 */
class ReplicatedPayloadGoldenTest extends TestCase
{
    use ReplicatedPayloadsFixture;

    private RecordingMultiChain $chain;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(UpgradeFixtures::captureInstant());
        $this->chain = $this->enableRecordingBridge();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function every_bridged_model_has_a_recorded_payload(): void
    {
        $recorded = self::payloadOrder();
        sort($recorded);

        $this->assertSame(self::bridgedModelNames(), $recorded, 'every model that uses the bridge has a recorded payload, and only those');
        $this->assertSame(array_keys(self::replicatedPayloads()['models']), $recorded);
    }

    #[Test]
    public function each_fixture_row_saved_through_eloquent_publishes_the_recorded_payload(): void
    {
        foreach (self::payloadOrder() as $name) {
            $entry = self::payloadEntry($name);
            $class = self::modelClass($name);

            $before = count($this->chain->published);
            $model = new $class();
            $model->forceFill(self::fixtureAttributes($name))->save();
            $published = array_slice($this->chain->published, $before);

            $this->assertCount(1, $published, "{$name}: one publish for one save");
            $this->assertSame($entry['id'], (string) $model->getKey(), "{$name}: saved with the fixture's own id");
            $this->assertSame($entry['published']['stream'], $published[0]['stream'], "{$name}: published on the recorded stream");
            $this->assertSame($entry['published']['key'], $published[0]['key'], "{$name}: published under the recorded key");
            $this->assertSame($entry['published']['json'], $published[0]['raw'], "{$name}: the published JSON text is the recorded one");
            $this->assertSame($entry['table'], $published[0]['entry']['tableName'] ?? null, "{$name}: tableName");
        }
    }

    #[Test]
    public function a_soft_delete_publishes_the_recorded_removal(): void
    {
        $saved = [];
        foreach (self::payloadOrder() as $name) {
            $class = self::modelClass($name);
            $model = new $class();
            $model->forceFill(self::fixtureAttributes($name))->save();
            $saved[$name] = $model;
        }

        $softDeletes = self::replicatedPayloads()['soft_deletes'];
        $this->assertSame(['PlaidTransaction', 'PlaidRecurringStream'], array_column($softDeletes, 'model'), 'premise: the recorded removals');

        foreach ($softDeletes as $removal) {
            $model = $saved[$removal['model']];
            $this->assertSame($removal['id'], (string) $model->getKey());

            $before = count($this->chain->published);
            $model->delete();
            $published = array_slice($this->chain->published, $before);

            $this->assertCount(1, $published, "{$removal['model']}: one publish for one removal");
            $this->assertSame($removal['published']['stream'], $published[0]['stream']);
            $this->assertSame($removal['published']['key'], $published[0]['key']);
            $this->assertSame($removal['published']['json'], $published[0]['raw'], "{$removal['model']}: the removal's JSON text is the recorded one");
            $this->assertSame(UpgradeFixtures::CAPTURE_INSTANT, $published[0]['entry']['tableData']['deleted_at'] ?? null, 'the removal carries deleted_at');
        }
    }

    #[Test]
    public function no_payload_carries_the_access_material_or_its_ids(): void
    {
        $item = self::fixtureAttributes('PlaidItem');
        $owner = $this->makeUser(['id' => $item['user_id']]);
        $credential = $this->sentinelCredentials($owner);
        $secret = new PlaidItemSecret();
        $secret->forceFill(['user_id' => $owner->id, 'plaid_item_id' => $item['id'], 'access_token' => self::SENTINEL_ACCESS_TOKEN])->save();

        $before = count($this->chain->published);
        foreach (self::payloadOrder() as $name) {
            $class = self::modelClass($name);
            $model = new $class();
            $model->forceFill(self::fixtureAttributes($name))->save();
        }
        $this->assertCount(count(self::payloadOrder()), array_slice($this->chain->published, $before), 'premise: every fixture save published');

        $storedCredential = DB::table('plaid_credentials')->where('id', $credential->id)->sole();
        $storedSecret = DB::table('plaid_item_secrets')->where('id', $secret->id)->sole();
        $forbidden = [
            'the credential id'          => (string) $credential->id,
            'the item secret id'         => (string) $secret->id,
            'the stored client id'       => (string) $storedCredential->client_id,
            'the stored secret'          => (string) $storedCredential->secret,
            'the stored access token'    => (string) $storedSecret->access_token,
            'the client id plaintext'    => self::SENTINEL_CLIENT_ID,
            'the secret plaintext'       => self::SENTINEL_SECRET,
            'the access token plaintext' => self::SENTINEL_ACCESS_TOKEN,
        ];

        $text = $this->chain->allPayloadText();
        foreach ($forbidden as $what => $value) {
            $this->assertNotSame('', $value, "premise: {$what} is known");
            $this->assertStringNotContainsString($value, $text, "no published payload carries {$what}");
        }
        foreach ($this->chain->streams() as $stream) {
            $this->assertNotContains($stream, ['plaid_credentials', 'plaid_item_secrets'], 'access material is never published');
        }
    }
}
