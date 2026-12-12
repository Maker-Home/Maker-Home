<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecurity;

use App\Contracts\People\SignInAddressRepository;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Support\Str;

/**
 * No telling who is on file from the frontend's change of sign-in address (docs/design.md SEC-16): an
 * address another person signs in with, an address nobody has, and an ask past the day's number of a
 * person's own asks, which sends nothing, are all answered alike.
 */
final class SameAnswerTest extends FrontendSecurityTestCase
{
    public function test_an_address_on_file_one_that_is_not_and_an_ask_past_the_days_number_are_answered_alike(): void
    {
        $this->settings->set(SignInPagesSettings::OWN_SIGN_IN_ADDRESS_ASKS_PER_DAY, 1);
        $taken = $this->app->make(SignInAddressRepository::class)->findForPerson($this->people->withSignIn())?->value;
        $this->assertIsString($taken);
        $nobodys = 'nobody-'.Str::lower(Str::random(10)).'@example.org';
        $pastTheNumber = 'past-'.Str::lower(Str::random(10)).'@example.org';
        $first = $this->throughFrontend();
        $second = $this->throughFrontend();

        $responses = [];
        foreach ([[$first, $taken], [$second, $nobodys], [$second, $pastTheNumber]] as [$browser, $address]) {
            $this->proven($browser['session'], 'requestOwnSignInAddressChange', $browser['person']);
            $responses[] = $this->callOperation('POST', $this->pathOf($browser['person'], 'ownSignInAddressChanges'), ['address' => $address], $browser['headers']);
        }
        $this->workQueue();

        foreach ($responses as $response) {
            $response->assertStatus(202);
            $this->assertSame('', $response->getContent());
            $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        }
        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $taken), 'An address on file is asked like any other.');
        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $nobodys));
        $this->assertSame([], $this->notifier->to(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $pastTheNumber), 'Past the day\'s number nothing is sent.');
    }
}
