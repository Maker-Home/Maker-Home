<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

use App\Enums\Catalogue\HookName;
use App\Support\FirstParty\FirstPartyCall;

/**
 * A sign-in from a new device through a first-party frontend is told (docs/design.md MSG-2, SEC-21): the
 * sign-in session records the device the frontend stated for the browser, a browser that had not signed in
 * with the address announces `signIn.newDevice` for the person, and the same browser signing in again does
 * not.
 */
final class NewDeviceTest extends FrontendSignInTestCase
{
    public function test_a_new_browser_is_announced_once_and_its_session_records_the_stated_device(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $device = 'A sample phone browser '.$person->public_id;

        $first = $this->signIn($this->addressOf($person), more: [FirstPartyCall::DEVICE_HEADER => $device]);
        $handle = $this->handleOf($this->signOut($this->handleOf($first)));
        $this->signIn($this->addressOf($person), handle: $handle, more: [FirstPartyCall::DEVICE_HEADER => $device]);

        $about = array_values(array_filter($this->announced(HookName::SignInNewDevice), static fn (array $details): bool => $details['personId'] === $person->public_id));
        $this->assertCount(1, $about, 'Only the first sign-in of the browser is from a new device.');
        $sessions = $this->openSessionsOf($person);
        $this->assertCount(1, $sessions);
        $this->assertSame($device, $sessions[0]->device);
    }

    public function test_a_sign_in_through_the_frontend_that_states_no_device_never_records_the_frontend_server_as_it(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);

        $this->signIn($this->addressOf($person), more: ['User-Agent' => 'The frontend server\'s own HTTP library'])->assertStatus(200);

        $sessions = $this->openSessionsOf($person);
        $this->assertCount(1, $sessions);
        $this->assertSame('A browser that did not say what it is', $sessions[0]->device);
    }
}
