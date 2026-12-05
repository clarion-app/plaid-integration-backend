<?php

namespace Tests\Unit\Support;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Support\KeyFingerprint;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * T011 — the key fingerprint each link records (research R1): it identifies
 * the Plaid client an access token belongs to. Rotating only the secret must
 * not change it; switching environment or client id must.
 */
class KeyFingerprintTest extends TestCase
{
    #[Test]
    public function it_is_the_sha256_of_environment_colon_client_id(): void
    {
        $fingerprint = KeyFingerprint::of('sandbox', self::SENTINEL_CLIENT_ID);

        $this->assertSame(hash('sha256', 'sandbox:'.self::SENTINEL_CLIENT_ID), $fingerprint);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $fingerprint);
    }

    #[Test]
    public function a_different_environment_gives_a_different_fingerprint(): void
    {
        $this->assertNotSame(
            KeyFingerprint::of('sandbox', self::SENTINEL_CLIENT_ID),
            KeyFingerprint::of('production', self::SENTINEL_CLIENT_ID),
        );
    }

    #[Test]
    public function a_different_client_id_gives_a_different_fingerprint(): void
    {
        $this->assertNotSame(
            KeyFingerprint::of('sandbox', self::SENTINEL_CLIENT_ID),
            KeyFingerprint::of('sandbox', 'another-client-id-0000'),
        );
    }

    #[Test]
    public function a_different_secret_does_not_change_the_fingerprint_of_a_credential(): void
    {
        $one = (new PlaidCredential())->forceFill([
            'environment' => 'sandbox',
            'client_id'   => self::SENTINEL_CLIENT_ID,
            'secret'      => self::SENTINEL_SECRET,
        ]);
        $two = (new PlaidCredential())->forceFill([
            'environment' => 'sandbox',
            'client_id'   => self::SENTINEL_CLIENT_ID,
            'secret'      => 'rotated-secret-fixture',
        ]);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', KeyFingerprint::forCredential($one));
        $this->assertSame(KeyFingerprint::forCredential($one), KeyFingerprint::forCredential($two));
        $this->assertSame(KeyFingerprint::of('sandbox', self::SENTINEL_CLIENT_ID), KeyFingerprint::forCredential($one));
    }
}
