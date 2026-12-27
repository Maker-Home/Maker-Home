<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Models\Certifications\Certification;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignInPages\Passwords;
use Database\Fixtures\AdminCertificationDocumentsScreensFixture;
use Illuminate\Testing\TestResponse;

/**
 * The fixture the browser spec of a steward writing their certification's documents builds with
 * (docs/codingStandards.md, Tests).
 */
final class AdminCertificationDocumentsScreensFixtureTest extends AttachedDocumentsTestCase
{
    private const string PASSWORD = 'a steward password long enough';

    public function test_its_steward_reaches_a_certification_of_their_area_alone_and_two_stewards_never_meet(): void
    {
        $fixture = $this->app->make(AdminCertificationDocumentsScreensFixture::class);
        $one = $fixture->steward(self::PASSWORD);
        $two = $fixture->steward(self::PASSWORD);
        $ours = $fixture->certification($one['area']->public_id, 'Fixture bench one')['certification'];
        $theirs = $fixture->certification($two['area']->public_id, 'Fixture bench two')['certification'];
        $calls = $this->callers->signedIn($one['person'])['headers'];
        $make = fn (Certification $certification): TestResponse => $this->callOperation('POST', '/api/v1/certifications/'.$certification->public_id.'/documents', ['title' => 'Fixture procedure', 'body' => ''], [...$calls, 'Idempotency-Key' => 'fixture-'.$certification->public_id]);

        $made = $make($ours)->assertStatus(201);
        $this->callOperation('GET', '/api/v1/certifications?documentId='.$made->json('id'), headers: $calls)->assertStatus(200)->assertJsonPath('items.*.id', [$ours->public_id]);
        // Another area's certification is refused as one of none is, so it is not told to be there (PRM-5).
        $make($theirs)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertNotSame($one['area']->public_id, $two['area']->public_id);
        $this->assertNotSame($one['role']->public_id, $two['role']->public_id);
        $this->assertNotSame($one['address'], $two['address']);
        $this->assertSame($one['area']->id, $ours->area_id);
        $this->assertTrue($this->app->make(Passwords::class)->matches($one['person'], self::PASSWORD));
        $this->assertTrue($this->app->make(SecondFactorService::class)->isSetUp($one['person']));
        $this->assertCount(10, $one['recoveryCodes']);
    }
}
