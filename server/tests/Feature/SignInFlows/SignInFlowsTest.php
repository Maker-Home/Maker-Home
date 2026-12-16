<?php

declare(strict_types=1);

namespace Tests\Feature\SignInFlows;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\FrontendSignIn\FrontendSignInState;
use App\Enums\SignInPages\LinkType;
use App\Models\People\Person;
use App\Models\SignInPages\SignInLink;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\Reauthenticating;
use App\Services\SignInPages\SignInFlows;
use App\Services\SignInPages\SignInLinks;
use App\Services\SignInPages\SignIns;
use App\Support\Api\RefusalResponse;
use App\Support\Refusal;
use App\Support\SignInPages\LinkDetails;
use App\Support\SignInPages\LinkOpened;
use App\Support\SignInPages\LinkPresses;
use App\Support\SignInPages\OpenedLink;
use App\Support\SignInPages\SignInOutcome;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\SignInPages\SignInPagesSettings;
use App\Support\SignInPages\SignInPagesUrls;
use Tests\ApiTestCase;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\FirstParty\OnlyFrontends;

/**
 * The flows of signing in and of links (docs/design.md API-13, SEC-2, SEC-16, SEC-20, R96, R99, R141,
 * R270, R271): each outcome a page and an operation share, the state beside the page's next address, and
 * each refusal by its code; a link asked through a frontend lands there; a press made with a handle the
 * store no longer held is known by the handle it stated; and the device a frontend states is the one
 * recorded.
 */
final class SignInFlowsTest extends SignInFlowsTestCase
{
    public function test_a_right_password_signs_the_browser_in_and_says_where_the_page_goes(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);

        $request = $this->flowRequest();
        $outcome = $this->flows()->byPassword($request, $this->addressOf($person), self::PASSWORD, null);
        $this->finish($request);

        $this->assertInstanceOf(SignInOutcome::class, $outcome);
        $this->assertSame(FrontendSignInState::SignedIn, $outcome->state);
        $this->assertSame(SignInPagesUrls::SECURITY, $outcome->next);
        $this->assertCount(1, $this->openSessionsOf($person));
    }

    public function test_a_person_with_a_second_factor_is_asked_for_it_and_nothing_is_signed_in(): void
    {
        $made = $this->withAuthenticator();

        $outcome = $this->flows()->byPassword($this->flowRequest(), $this->addressOf($made['person']), self::PASSWORD, null);

        $this->assertInstanceOf(SignInOutcome::class, $outcome);
        $this->assertSame(FrontendSignInState::SecondFactorNeeded, $outcome->state);
        $this->assertStringStartsWith('/signIn/secondFactor', $outcome->next);
        $this->assertSame([], $this->openSessionsOf($made['person']));
    }

    public function test_a_wrong_password_and_an_address_nobody_signs_in_with_are_refused_alike(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);

        $wrong = $this->flows()->byPassword($this->flowRequest(), $this->addressOf($person), 'not the password at all', null);
        $nobody = $this->flows()->byPassword($this->flowRequest(), 'nobody-'.bin2hex(random_bytes(4)).'@example.org', self::PASSWORD, null);

        foreach ([$wrong, $nobody] as $refusal) {
            $this->assertInstanceOf(Refusal::class, $refusal);
            $this->assertSame(RefusalCode::SignInRefused, $refusal->code);
            $this->assertSame(['password' => SignInFlows::WRONG], ApiTestCase::withoutTags($refusal->fields));
        }
        $this->assertInstanceOf(Refusal::class, $wrong);
        $this->assertInstanceOf(Refusal::class, $nobody);
        $this->assertSame($wrong->message, $nobody->message);
        $this->assertSame([], $this->openSessionsOf($person));
    }

    public function test_a_right_password_shorter_than_the_account_now_asks_is_refused_as_too_short(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->settings->set(SignInPagesSettings::PASSWORD_LEAST_LENGTH, strlen(self::PASSWORD) + 5);

        $refused = $this->flows()->byPassword($this->flowRequest(), $this->addressOf($person), self::PASSWORD, null);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::PasswordTooShort, $refused->code);
        $this->assertSame([], $this->openSessionsOf($person));
    }

    public function test_a_password_held_after_wrong_ones_is_refused_over_the_limit_with_the_seconds_to_wait(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 1);
        $address = $this->addressOf($person);
        $this->flows()->byPassword($this->flowRequest(), $address, 'a first wrong password', null);
        $this->flows()->byPassword($this->flowRequest(), $address, 'a second wrong password', null);

        $held = $this->flows()->byPassword($this->flowRequest(), $address, self::PASSWORD, null);

        $this->assertInstanceOf(RefusalResponse::class, $held);
        $this->assertSame(RefusalCode::OverLimit, $held->refusal->code);
        $this->assertSame(429, $held->getStatusCode());
        $this->assertGreaterThan(0, (int) $held->headers->get('Retry-After'));
        $this->assertSame([], $this->openSessionsOf($person), 'The right password was not checked.');
    }

    public function test_a_link_lands_on_the_frontend_it_was_asked_from_and_one_asked_from_none_on_the_server_while_none_is_registered(): void
    {
        $person = $this->people->withSignIn();
        $address = $this->addressOf($person);
        $origin = $this->app->make(MarkedFrontends::class)->make()->origin;

        $this->assertTrue($this->flows()->askLink($this->flowRequest(self::newKey()), $address, LinkType::SignIn, $origin, null));
        $this->workQueue();
        $onFrontend = $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $address);
        $this->cookie = null;
        $onServer = $this->app->make(OnlyFrontends::class)->among(static function (): void {}, function () use ($address): array {
            $this->assertTrue($this->flows()->askLink($this->flowRequest(), $address, LinkType::Reset, null, null));
            $this->workQueue();

            return $this->notifier->to(SignInPagesNotices::RESET_LINK, $address);
        });

        $this->assertCount(1, $onFrontend);
        $this->assertIsString($onFrontend[0]->secrets['link'] ?? null);
        $this->assertStringStartsWith($origin.'/sign-in/link?secret=', $onFrontend[0]->secrets['link']);
        $this->assertCount(1, $onServer);
        $this->assertIsString($onServer[0]->secrets['link'] ?? null);
        $this->assertStringStartsWith(rtrim((string) config('app.url'), '/').SignInPagesUrls::LINK.'?secret=', $onServer[0]->secrets['link']);
        $opened = $this->flows()->openLink($this->flowRequest(), self::secretOf($onFrontend[0]->secrets['link']), LinkType::SignIn);
        $this->assertInstanceOf(LinkOpened::class, $opened, 'The secret that landed on the frontend opens its link.');
    }

    public function test_a_link_through_a_key_is_counted_by_the_addresss_numbers_the_pages_spend_too(): void
    {
        $person = $this->people->withSignIn();
        $address = $this->addressOf($person);
        $this->settings->set(SignInPagesSettings::LINKS_TO_ADDRESS_PER_HOUR, 1);
        $key = self::newKey();
        $this->browse('POST', '/signIn/link', ['address' => $address]);

        $this->cookie = null;
        $lastWay = $this->flows()->askLink($this->flowRequest($key), $address, LinkType::SignIn, null, null);
        $this->cookie = null;
        $past = $this->flows()->askLink($this->flowRequest($key), $address, LinkType::SignIn, null, null);

        $this->assertTrue($lastWay, 'Past the number the interval\'s one link still goes.');
        $this->assertInstanceOf(RefusalResponse::class, $past);
        $this->assertSame(RefusalCode::OverLimit, $past->refusal->code);
        $this->assertNotNull($past->headers->get('Retry-After'));
        $this->assertSame(2, $this->waitingJobs(), 'The page\'s link and the last way in; the refused one pushed nothing.');
    }

    public function test_a_link_opens_only_for_the_types_a_caller_takes_and_says_whose_it_is(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::Reset);
        $secret = self::secretOf($issued->url);

        $other = $this->flowRequest();
        $refused = $this->flows()->openLink($other, $secret, LinkType::SignIn);
        $this->finish($other);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::LinkNotWorking, $refused->code);
        $this->assertInstanceOf(Refusal::class, $this->flows()->getOpenedDetails($this->flowRequest(), LinkType::Reset), 'A link refused is not kept.');

        $request = $this->flowRequest();
        $opened = $this->flows()->openLink($request, $secret, LinkType::SignIn, LinkType::Reset);
        $this->finish($request);
        $details = $this->flows()->getOpenedDetails($this->flowRequest(), LinkType::Reset);

        $this->assertInstanceOf(LinkOpened::class, $opened);
        $this->assertSame(LinkType::Reset, $opened->type);
        $this->assertSame(SignInPagesUrls::NEW_PASSWORD, $opened->next);
        $this->assertInstanceOf(LinkDetails::class, $details);
        $this->assertSame($person->display_name, $details->name);
        $this->assertSame($this->addressOf($person), $details->signInAddress);
        $this->assertNull($details->replaces);
        $this->assertSame($this->app->make(Passwords::class)->minPasswordLength($person), $details->minPasswordLength);
        $this->assertNull($details->stepFirst);
        $this->assertNull($this->link($issued->link)->used_at, 'Opening never acts.');
    }

    public function test_a_link_opened_in_a_browser_signed_in_as_someone_else_says_whom_a_press_replaces(): void
    {
        $signedIn = $this->people->withSignIn();
        $this->givePassword($signedIn);
        $request = $this->flowRequest();
        $this->flows()->byPassword($request, $this->addressOf($signedIn), self::PASSWORD, null);
        $this->finish($request);
        $person = $this->people->withSignIn();
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::SignIn);

        $request = $this->flowRequest();
        $this->flows()->openLink($request, self::secretOf($issued->url));
        $this->finish($request);
        $details = $this->flows()->getOpenedDetails($this->flowRequest(), LinkType::SignIn);

        $this->assertInstanceOf(LinkDetails::class, $details);
        $this->assertSame($signedIn->display_name, $details->replaces);
    }

    public function test_a_press_signs_in_and_a_second_press_with_the_handle_the_store_no_longer_held_is_answered_as_the_first(): void
    {
        $person = $this->people->withSignIn();
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::SignIn);
        $request = $this->flowRequest(self::newKey());
        $this->flows()->openLink($request, self::secretOf($issued->url), LinkType::SignIn);
        $this->finish($request);
        $handle = (string) $this->cookie;

        $press = $this->flowRequest(self::newKey());
        $first = $this->flows()->pressLink($press);
        $this->finish($press);
        $this->cookie = null;
        $again = $this->flows()->pressLink($this->flowRequest(self::newKey(), [LinkPresses::PRESSED_AS => hash('sha256', $handle)]));
        $this->cookie = null;
        $stranger = $this->flows()->pressLink($this->flowRequest(self::newKey()));

        $this->assertInstanceOf(SignInOutcome::class, $first);
        $this->assertSame(FrontendSignInState::SignedIn, $first->state);
        $this->assertInstanceOf(SignInOutcome::class, $again);
        $this->assertSame(FrontendSignInState::SignedIn, $again->state);
        $this->assertSame($first->next, $again->next);
        $this->assertInstanceOf(Refusal::class, $stranger);
        $this->assertSame(RefusalCode::LinkNotWorking, $stranger->code);
        $this->assertCount(1, $this->openSessionsOf($person), 'The second press started nothing new.');
    }

    public function test_a_password_from_a_link_is_refused_by_its_rules_waits_for_a_second_factor_and_then_signs_in(): void
    {
        $plain = $this->people->withSignIn();
        $this->openIn($this->app->make(SignInLinks::class)->issue($plain, LinkType::Reset)->link, $plain);
        $short = $this->flows()->setPassword($this->flowRequest(), 'short', null, null);
        $outcome = $this->flows()->setPassword($this->flowRequest(), 'a long enough new password', null, null);

        $this->assertInstanceOf(Refusal::class, $short);
        $this->assertSame(RefusalCode::InvalidArgument, $short->code);
        $this->assertArrayHasKey('password', $short->fields);
        $this->assertInstanceOf(SignInOutcome::class, $outcome);
        $this->assertSame(FrontendSignInState::SignedIn, $outcome->state);
        $this->assertTrue($this->app->make(Passwords::class)->matches($plain, 'a long enough new password'));

        $made = $this->withAuthenticator();
        $this->cookie = null;
        $link = $this->app->make(SignInLinks::class)->issue($made['person'], LinkType::Reset)->link;
        $this->openIn($link, $made['person']);
        $waits = $this->flows()->setPassword($this->flowRequest(), 'a long enough new password', null, null);

        $this->assertInstanceOf(SignInOutcome::class, $waits);
        $this->assertSame(FrontendSignInState::SecondFactorNeeded, $waits->state);
        $this->assertNull($this->link($link)->used_at);
        $this->assertTrue($this->app->make(Passwords::class)->matches($made['person'], self::PASSWORD), 'Nothing changed.');
    }

    public function test_the_device_a_frontend_states_is_the_one_shown_and_cut_short(): void
    {
        $signIns = $this->app->make(SignIns::class);

        $this->assertSame('A test browser', $signIns->deviceOf($this->flowRequest()));
        $this->assertSame('The browser the frontend saw', $signIns->deviceOf($this->flowRequest(self::newKey(), [SignIns::CALLER_DEVICE => '  The browser the frontend saw  '])));
        $this->assertSame(200, mb_strlen($signIns->deviceOf($this->flowRequest(self::newKey(), [SignIns::CALLER_DEVICE => str_repeat('é', 300)]))));
        $this->assertSame('A browser that did not say what it is', $signIns->deviceOf($this->flowRequest(self::newKey(), [SignIns::CALLER_DEVICE => ' '])));
        $this->assertSame('A browser that did not say what it is', $signIns->deviceOf($this->flowRequest(self::newKey(), [Reauthenticating::FIRST_PARTY_ORIGIN => 'https://front.example.org'], 'The frontend server\'s own HTTP library')), 'Through the first-party step the request\'s own User-Agent is never read.');
    }

    public function test_a_sign_in_through_a_frontend_records_the_device_it_stated(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);

        $request = $this->flowRequest(self::newKey(), [SignIns::CALLER_DEVICE => 'A phone the frontend named']);
        $this->flows()->byPassword($request, $this->addressOf($person), self::PASSWORD, null);

        $sessions = $this->openSessionsOf($person);
        $this->assertCount(1, $sessions);
        $this->assertSame('A phone the frontend named', $sessions[0]->device);
    }

    /**
     * Open a link in the browser, as its landing would, a new browser session for it.
     *
     * @param  SignInLink  $link  The link.
     * @param  Person  $person  Its person.
     */
    private function openIn(SignInLink $link, Person $person): void
    {
        $this->assertSame($person->id, $link->person_id);
        $request = $this->flowRequest();
        OpenedLink::keep($request->session(), $link->public_id);
        $this->finish($request);
    }

    /**
     * A link as it is stored now.
     *
     * @param  SignInLink  $link  The link.
     */
    private function link(SignInLink $link): SignInLink
    {
        return (new SignInLink)->newQuery()->whereKey($link->id)->firstOrFail();
    }
}
