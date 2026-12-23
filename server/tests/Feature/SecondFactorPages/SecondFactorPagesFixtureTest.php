<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Enums\SignInPages\LinkType;
use App\Models\SignInPages\SignInLink;
use Database\Fixtures\SecondFactorPagesFixture;

/**
 * The fixture the browser specs build their people with (`docs/codingStandards.md`, Tests): a person whose app's secret
 * and recovery codes work on the pages, and a new system admin with a set-up link whose role's powers are not live
 * until they have a second factor.
 */
final class SecondFactorPagesFixtureTest extends SecondFactorPagesTestCase
{
    public function test_a_person_with_an_app_signs_in_with_the_secret_it_hands_back(): void
    {
        $made = $this->app->make(SecondFactorPagesFixture::class)->withAuthenticator(self::PASSWORD);

        $this->assertTrue($this->factors->isSetUp($made['person']));
        $this->assertCount(10, $made['recoveryCodes']);
        $this->signInWithCode(['person' => $made['person'], 'secret' => $made['secret'], 'recoveryCodes' => $made['recoveryCodes']]);
    }

    public function test_a_new_system_admin_has_a_set_up_link_and_no_live_powers(): void
    {
        $fixture = $this->app->make(SecondFactorPagesFixture::class);

        $made = $fixture->systemAdminWithSetUpLink();

        $this->assertStringStartsWith('/signIn/links?secret=', $made['link']);
        $this->assertSame(LinkType::SetUp, (new SignInLink)->newQuery()->where('person_id', $made['person']->id)->firstOrFail()->type);
        $this->assertSame('/signIn/security/secondFactor', $this->step()->getSetUpStep($made['person']));
        $this->assertFalse($fixture->rolePowersLive($made['address']));
    }
}
