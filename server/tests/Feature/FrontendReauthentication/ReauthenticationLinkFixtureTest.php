<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendReauthentication;

use App\Contracts\People\SignInAddressRepository;
use Database\Fixtures\SignInPagesFixture;

/**
 * The sign-in pages' fixture's link for a reauthentication, which the browser specs of the dialog open as a
 * person's mailbox would hold it (docs/design.md SEC-59): it is for the reauthentication the person's browser asked
 * last and that still waits, it lands at the frontend's path for a reauthentication's link, its secret opens that
 * reauthentication, and with no reauthentication waiting none is made.
 */
final class ReauthenticationLinkFixtureTest extends FrontendReauthenticationTestCase
{
    public function test_the_link_is_for_the_reauthentication_that_waits_and_lands_at_the_frontends_path(): void
    {
        $browser = $this->browser();
        $reauthenticationId = (string) $this->begin($browser, 'makePersonalToken', ['personId' => $browser['person']->public_id])->json('id');
        $address = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($browser['person'])?->value;

        $path = $this->app->make(SignInPagesFixture::class)->reauthenticationLink($address);

        $this->assertStringStartsWith('/confirm/link?secret=', $path);
        $this->dialog($browser, '/frontendReauthentications/openedLinks', ['secret' => self::secretOf($path)])
            ->assertStatus(200)->assertJsonPath('reauthenticationId', $reauthenticationId);
    }

    public function test_with_no_reauthentication_waiting_no_link_is_made(): void
    {
        $browser = $this->browser();
        $reauthenticationId = (string) $this->begin($browser, 'makePersonalToken', ['personId' => $browser['person']->public_id])->json('id');
        $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'password', 'answer' => self::PASSWORD])->assertStatus(204);
        $address = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($browser['person'])?->value;

        $this->expectException(\InvalidArgumentException::class);
        $this->app->make(SignInPagesFixture::class)->reauthenticationLink($address);
    }
}
