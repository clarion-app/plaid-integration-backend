<?php

namespace Tests\Feature\Upgrade;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidStatement;
use ClarionApp\PlaidIntegration\Statements\StatementStore;
use ClarionApp\PlaidIntegration\Support\KeyFingerprint;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingMultiChain;
use Tests\Support\UpgradeFixtures;
use Tests\TestCase;

/**
 * Values the Laravel 11 line encrypted are still read: a user's Plaid keys
 * and a link's access token through their models, and a stored statement
 * document through GET statements/{id}/document. Under the fixture's key, and
 * after a key rotation that keeps it in app.previous_keys. Neither the
 * ciphertexts nor the plaintexts reach a published payload or a log message.
 */
class EncryptedColumnReadbackTest extends TestCase
{
    /** The key a rotated node uses now; the fixture's key is its previous one. */
    private const ROTATED_KEY = 'base64:cm90YXRlZC1hZnRlci10aGUtdXBncmFkZS1rZXkhISE=';

    private const ROTATED = 'a new app.key with the fixture key in app.previous_keys';

    /** @var list<array{level: string, message: string, context: array}> */
    private array $logged = [];

    private RecordingMultiChain $chain;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        if ($this->dataName() === self::ROTATED) {
            UpgradeFixtures::useRotatedAppKey($app, self::ROTATED_KEY);
        } else {
            UpgradeFixtures::useAppKey($app);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(UpgradeFixtures::captureInstant());
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = ['level' => $event->level, 'message' => (string) $event->message, 'context' => $event->context];
        });
        $this->chain = $this->enableRecordingBridge();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public static function keys(): array
    {
        return [
            'the fixture key' => [false],
            self::ROTATED     => [true],
        ];
    }

    #[Test]
    #[DataProvider('keys')]
    public function the_access_material_stored_on_laravel_11_reads_back_through_its_models(bool $rotated): void
    {
        $this->assertKeyInEffect($rotated);
        $fixture = UpgradeFixtures::load('encrypted-values.json');
        $this->assertSame(UpgradeFixtures::APP_KEY, $fixture['app_key'], 'premise: captured under the fixture key');
        $owner = $this->owner($fixture['statement_document']['owner_id']);

        $rows = $this->insertAccessMaterial($fixture['access_material'], $owner->id);

        $credential = PlaidCredential::findOrFail($rows['plaid_credentials']);
        $secret = PlaidItemSecret::findOrFail($rows['plaid_item_secrets']);
        foreach ($fixture['access_material'] as $entry) {
            $model = $entry['table'] === 'plaid_credentials' ? $credential : $secret;
            $this->assertSame($entry['plaintext'], $model->{$entry['column']}, "{$entry['table']}.{$entry['column']} decrypts to what Laravel 11 encrypted");
        }

        $this->assertNothingCarries($this->forbiddenValues($fixture));
    }

    #[Test]
    #[DataProvider('keys')]
    public function a_statement_document_stored_on_laravel_11_is_served_as_its_plaintext(bool $rotated): void
    {
        $this->assertKeyInEffect($rotated);
        $fixture = UpgradeFixtures::load('encrypted-values.json');
        $document = $fixture['statement_document'];
        $owner = $this->owner($document['owner_id']);
        $this->insertAccessMaterial($fixture['access_material'], $owner->id);

        $statement = $this->storedStatement($owner, $document['statement_id'], $document['plaid_statement_id'], $document['document_bytes']);
        $this->recordStoredDownload($statement, $document['attempt_id'], $document['file_name']);
        $store = $this->app->make(StatementStore::class);
        $file = base64_decode($document['file_base64'], true);
        file_put_contents($store->path($document['file_name']), $file);
        $this->assertStringNotContainsString('upgrade fixture', $file, 'premise: the stored file holds no plaintext');

        $response = $this->actingAs($owner, 'api')->get($this->api('/statements/'.$statement->id.'/document'));

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame($document['plaintext'], $response->streamedContent(), 'the streamed body is the plaintext Laravel 11 encrypted');

        // A statement whose file is not on disk is refused and logged, so the
        // log search below covers a real package message with its context.
        $missing = $this->storedStatement($owner, '09f59c63-0317-5c25-9ab6-000000000000', 'stmt-upgrade-encrypted-missing', 10);
        $this->recordStoredDownload($missing, 'f0f00000-0159-4f00-8f00-0000000000ff', 'f0f00000-0159-4f00-8f00-0000000000ff.cps');
        $this->actingAs($owner, 'api')->get($this->api('/statements/'.$missing->id.'/document'))->assertStatus(500);
        $this->assertTrue(collect($this->logged)->contains(fn (array $line) => $line['message'] === 'plaid-integration: statement document cannot be read'
            && ($line['context']['statement_id'] ?? null) === $missing->id), 'premise: the package logged the unreadable document');

        $this->assertNotSame([], $this->chain->published, 'premise: the bridged rows were published');
        $this->assertNothingCarries($this->forbiddenValues($fixture) + [
            'the stored document file' => $document['file_base64'],
            'the document text'        => 'upgrade fixture: a statement encrypted on Laravel 11',
        ]);
    }

    private function assertKeyInEffect(bool $rotated): void
    {
        if ($rotated) {
            $this->assertSame(self::ROTATED_KEY, config('app.key'), 'premise: the node uses a new key');
            $this->assertSame([UpgradeFixtures::APP_KEY], config('app.previous_keys'), 'premise: the fixture key is the previous one');
        } else {
            $this->assertSame(UpgradeFixtures::APP_KEY, config('app.key'), 'premise: the node uses the fixture key');
        }
    }

    private function owner(string $id): User
    {
        return $this->makeUser(['id' => $id]);
    }

    /**
     * The recorded ciphertexts inserted raw: one credential row and one item
     * secret row, with the recorded ids.
     *
     * @return array{plaid_credentials: string, plaid_item_secrets: string} the ids
     */
    private function insertAccessMaterial(array $entries, string $ownerId): array
    {
        $rows = [];
        foreach ($entries as $entry) {
            $rows[$entry['table']]['id'] = $entry['id'];
            $rows[$entry['table']][$entry['column']] = $entry['ciphertext'];
        }
        $this->assertSame(['plaid_credentials', 'plaid_item_secrets'], array_keys($rows), 'premise: a credential and an item secret');
        $this->assertSame(['id', 'client_id', 'secret'], array_keys($rows['plaid_credentials']));
        $this->assertSame(['id', 'access_token'], array_keys($rows['plaid_item_secrets']));

        $now = UpgradeFixtures::CAPTURE_INSTANT;
        DB::table('plaid_credentials')->insert($rows['plaid_credentials'] + [
            'user_id' => $ownerId, 'environment' => 'sandbox',
            'key_fingerprint' => KeyFingerprint::of('sandbox', self::SENTINEL_CLIENT_ID),
            'secret_updated_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('plaid_item_secrets')->insert($rows['plaid_item_secrets'] + [
            'plaid_item_id' => 'c0ffee15-9a11-4b0d-8e13-0000000e0159', 'user_id' => $ownerId,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return ['plaid_credentials' => $rows['plaid_credentials']['id'], 'plaid_item_secrets' => $rows['plaid_item_secrets']['id']];
    }

    /** A stored statement of a link of $owner, written through the models (so both are published). */
    private function storedStatement(User $owner, string $id, string $plaidStatementId, int $bytes): PlaidStatement
    {
        $itemId = 'c0ffee15-9a11-4b0d-8e13-0000000e0159';
        if (PlaidItem::find($itemId) === null) {
            (new PlaidItem())->forceFill([
                'id' => $itemId, 'user_id' => $owner->id, 'plaid_item_id' => 'item-upgrade-encrypted',
                'institution_id' => 'ins_upgrade_encrypted', 'institution_name' => 'Upgrade Encrypted Bank',
                'key_fingerprint' => KeyFingerprint::of('sandbox', self::SENTINEL_CLIENT_ID),
            ])->save();
        }

        $statement = new PlaidStatement();
        $statement->forceFill([
            'id' => $id, 'user_id' => $owner->id, 'plaid_item_id' => $itemId,
            'plaid_account_id' => '0a0a0a0a-0159-4a0a-8a0a-00000000000a', 'plaid_statement_id' => $plaidStatementId,
            'period_year' => 2026, 'period_month' => 11, 'posted_on' => '2026-11-30',
            'document_state' => 'stored', 'document_bytes' => $bytes, 'stored_at' => UpgradeFixtures::CAPTURE_INSTANT,
        ])->save();

        return $statement;
    }

    private function recordStoredDownload(PlaidStatement $statement, string $attemptId, string $fileName): void
    {
        DB::table('plaid_statement_downloads')->insert([
            'statement_id' => $statement->id, 'plaid_item_id' => $statement->plaid_item_id, 'attempt_id' => $attemptId,
            'attempts' => 1, 'first_attempt_at' => UpgradeFixtures::CAPTURE_INSTANT, 'last_attempt_at' => UpgradeFixtures::CAPTURE_INSTANT,
            'outcome' => 'stored', 'file_name' => $fileName, 'file_bytes' => 1, 'stored_at' => UpgradeFixtures::CAPTURE_INSTANT,
            'created_at' => UpgradeFixtures::CAPTURE_INSTANT, 'updated_at' => UpgradeFixtures::CAPTURE_INSTANT,
        ]);
    }

    /** @return array<string, string> each ciphertext and each plaintext of the access material */
    private function forbiddenValues(array $fixture): array
    {
        $values = [];
        foreach ($fixture['access_material'] as $entry) {
            $values["the {$entry['table']}.{$entry['column']} ciphertext"] = $entry['ciphertext'];
            $values["the {$entry['table']}.{$entry['column']} plaintext"] = $entry['plaintext'];
        }
        $values['the client id sentinel'] = self::SENTINEL_CLIENT_ID;
        $values['the secret sentinel'] = self::SENTINEL_SECRET;
        $values['the access token sentinel'] = self::SENTINEL_ACCESS_TOKEN;

        return $values;
    }

    /** @param array<string, string> $forbidden */
    private function assertNothingCarries(array $forbidden): void
    {
        $published = $this->chain->allPayloadText();
        $logs = json_encode($this->logged, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $logsEscaped = json_encode($this->logged, JSON_PARTIAL_OUTPUT_ON_ERROR);
        foreach ($forbidden as $what => $value) {
            $this->assertStringNotContainsString($value, $published, "no published payload carries {$what}");
            $this->assertStringNotContainsString($value, (string) $logs, "no log message or context carries {$what}");
            $this->assertStringNotContainsString($value, (string) $logsEscaped, "no log message or context carries {$what}");
        }
    }
}
