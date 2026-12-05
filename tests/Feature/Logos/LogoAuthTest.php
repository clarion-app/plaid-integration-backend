<?php

namespace Tests\Feature\Logos;

use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ServesLogos;
use Tests\TestCase;

/**
 * FR-013, SC-007, quickstart §7, research R10: through the real router with
 * `Accept: image/*` (what a browser sends for an <img>), a request with no
 * valid sign-in gets the same plain JSON 401 whether the id exists or not,
 * and never a redirect, a 500 or a byte of the picture.
 *
 * Red against the stub middleware: without AnswersJson the request is treated
 * as one that wants a page, and the unauthenticated handling asks for a login
 * route Clarion does not have.
 */
class LogoAuthTest extends TestCase
{
    use ServesLogos;

    private function assertPlain401(\Illuminate\Testing\TestResponse $response, string $label): void
    {
        $this->assertSame(401, $response->getStatusCode(), "{$label}: 401");
        $this->assertSame(['message' => 'Unauthenticated.'], json_decode((string) $response->getContent(), true), "{$label}: the plain JSON body");
        $this->assertStringContainsString('json', (string) $response->headers->get('Content-Type'), "{$label}: JSON");
        $this->assertNull($response->headers->get('Location'), "{$label}: no redirect");
    }

    #[Test]
    public function no_sign_in_gives_the_same_plain_401_for_a_stored_id_and_a_random_id_with_no_bytes(): void
    {
        $bytes = $this->pictureBytes('png');
        $stored = $this->pictureRow($bytes);
        $institution = $this->institutionPicture($this->makeUser()->id, 'ins_fixture_1', $bytes)->served_id;

        $responses = [];
        foreach (['a stored picture' => $stored, 'a stored institution logo' => $institution, 'a random id' => (string) Str::uuid()] as $label => $id) {
            $response = $this->get($this->api('/logos/'.$id), ['Accept' => 'image/*']);
            $this->assertPlain401($response, $label);
            $this->assertStringNotContainsString($bytes, (string) $response->getContent(), "{$label}: no image bytes");
            $responses[$label] = [$response->getStatusCode(), (string) $response->getContent(), $response->headers->get('Content-Type')];
        }
        $this->assertCount(1, array_unique(array_map('serialize', $responses)), 'identical for existing and unknown ids');
    }

    #[Test]
    public function an_invalid_bearer_is_the_same_401(): void
    {
        $id = $this->pictureRow($this->pictureBytes('png'));

        $response = $this->get($this->api('/logos/'.$id), ['Accept' => 'image/*', 'Authorization' => 'Bearer expired.or.invalid']);

        $this->assertPlain401($response, 'an invalid bearer');
    }

    #[Test]
    public function another_signed_in_user_gets_the_image(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $bytes = $this->pictureBytes('png');
        $institution = $this->institutionPicture($owner->id, 'ins_fixture_1', $bytes);
        $picture = $this->pictureRow($bytes);

        $this->fetchLogo($other, $picture)->assertOk();
        $response = $this->fetchLogo($other, $institution->served_id)->assertOk();
        $this->assertSame($bytes, $response->getContent(), 'logos are visible to any signed-in user (spec assumption)');
    }

    #[Test]
    public function a_signed_in_non_uuid_id_is_404(): void
    {
        $user = $this->makeUser();

        foreach (['not-a-uuid', '12345', 'logo.png', str_repeat('a', 36)] as $id) {
            $this->fetchLogo($user, $id)->assertNotFound();
        }
    }
}
