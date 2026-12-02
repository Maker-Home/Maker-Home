<?php

declare(strict_types=1);

namespace Tests\Feature\Links;

use App\Http\Controllers\Public\Registrations\ConfirmAddress;
use App\Http\Controllers\Public\Registrations\ShowManagedRegistration;
use App\Services\Admin\AdminFeedback;
use App\Services\Links\LinkTokens;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\PricingLevelAnswers;

/**
 * The two pages a registration's confirmation leads to (docs/design.md EVT-4, EVT-7, SEC-32), with the
 * client faked: each landing exchanges the secret and goes on to an address with none, keeping the token;
 * a link of the other type, or one that does not work, leads to the page that says so; the
 * registration's page shows that one registration, with when and where, and cancels it behind a box that
 * says first what is given back, or says it is too late, and afterwards says what is refunded and what
 * was added to the person's credit, as the server answered; where later registrations rest on it, it warns
 * and cancels them too; the address's page names nobody, says what the
 * press does, and once pressed says what it gave; and with no token either page says to open the link
 * again and calls nothing.
 */
final class RegistrationLinksTest extends PortalTestCase
{
    private const string LINK_SECRET = 'aRegistrationLinkSecretOfAtLeastOneHundredTwentyEightBits';

    private const string LINK_TOKEN = 'theRegistrationLinksOwnToken';

    private string $registrationId;

    private string $eventId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->registrationId = A::id('registration');
        $this->eventId = A::id('event');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function landings(): array
    {
        return [
            'manage' => ['/registrations/manage', 'manageRegistration', ''],
            'confirm the address' => ['/registrations/confirmAddress', 'confirmRegistrationAddress', '/addressConfirmation'],
        ];
    }

    #[DataProvider('landings')]
    public function test_a_landing_exchanges_the_secret_and_goes_on_to_an_address_without_it(string $landing, string $type, string $after): void
    {
        $this->api->answer('POST', '/api/v1/linkSessions', 201, $this->exchanged($type));

        $landed = $this->get($landing.'?secret='.self::LINK_SECRET);

        $landed->assertStatus(303)->assertRedirect('/registrations/'.$this->registrationId.$after)->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertSame(['secret' => self::LINK_SECRET], $this->api->callsTo('POST', '/api/v1/linkSessions')[0]['body']);
        $session = (string) json_encode($this->app->make(Session::class)->all());
        $this->assertStringContainsString(self::LINK_TOKEN, $session, 'The token is kept.');
        $this->assertStringNotContainsString(self::LINK_SECRET, $session, 'The secret is kept nowhere.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/eventRegistrations/'.$this->registrationId.'/confirmAddress'), 'Opening the link does nothing more.');
    }

    /**
     * @return array<string, array{0: list<string>}>
     */
    public static function orders(): array
    {
        return [
            'manage first' => [['manageRegistration', 'confirmRegistrationAddress']],
            'confirm first' => [['confirmRegistrationAddress', 'manageRegistration']],
        ];
    }

    /**
     * @param  list<string>  $types  The links' types, in the order they are opened.
     */
    #[DataProvider('orders')]
    public function test_both_links_of_one_registration_open_in_either_order(array $types): void
    {
        $landings = ['manageRegistration' => '/registrations/manage', 'confirmRegistrationAddress' => '/registrations/confirmAddress'];
        foreach ($types as $type) {
            $this->api->answer('POST', '/api/v1/linkSessions', 201, $this->exchanged($type));
        }
        foreach ($types as $type) {
            $this->get($landings[$type].'?secret='.self::LINK_SECRET)->assertStatus(303)->assertHeader('Location', $type === 'manageRegistration' ? '/registrations/'.$this->registrationId : '/registrations/'.$this->registrationId.'/addressConfirmation');
        }
        $this->api->answer('GET', '/api/v1/eventRegistrations/'.$this->registrationId, 200, $this->registration('confirmed'));
        $this->scriptEvent();

        $this->get('/registrations/'.$this->registrationId)->assertOk()->assertSee('You are registered.')->assertDontSee('Open that link again');
        $this->get('/registrations/'.$this->registrationId.'/addressConfirmation')->assertOk()->assertSee('Confirm my email address</button>', false)->assertDontSee('Press that button again.');
    }

    public function test_a_link_of_the_other_type_and_a_landing_with_no_secret_lead_to_the_page_that_says_it_does_not_work(): void
    {
        $this->api->answer('POST', '/api/v1/linkSessions', 201, $this->exchanged('confirmRegistrationAddress'));

        $this->get('/registrations/manage?secret='.self::LINK_SECRET)->assertRedirect('/registrations/notWorking');
        $this->get('/registrations/confirmAddress')->assertRedirect('/registrations/notWorking');

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/linkSessions'));
        $this->assertNull(session(LinkTokens::SESSION));
    }

    public function test_a_link_that_does_not_work_says_so_in_the_servers_words_and_offers_to_sign_in(): void
    {
        $this->api->answer('POST', '/api/v1/linkSessions', 401, A::refusal('linkRefused', 'This link does not work any more.'));

        $this->get('/registrations/manage?secret='.self::LINK_SECRET)->assertRedirect('/registrations/notWorking');

        $this->get('/registrations/notWorking')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSeeInOrder(['This link does not work', 'This link does not work any more.', 'Sign in'], false);
    }

    public function test_the_registrations_page_shows_that_one_registration_and_cancels_it_behind_a_box_that_says_what_is_given_back(): void
    {
        $this->holdToken('manageRegistration');
        $this->api->answer('GET', '/api/v1/eventRegistrations/'.$this->registrationId, 200, $this->registration('confirmed'))
            ->answer('GET', '/api/v1/eventRegistrations/'.$this->registrationId, 200, $this->registration('canceled'));
        $this->scriptEvent();

        $page = $this->get('/registrations/'.$this->registrationId);

        $page->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $page->assertSeeInOrder([ShowManagedRegistration::TITLE, 'Sample class', 'You are registered.', 'Attendees', 'Sample Visitor', 'When and where', '2:00 pm to 4:00 pm · Area one',
            'Price', '$35.00', 'Cancel my registration</summary>', 'Cancel your registration?', 'action="http://localhost/registrations/'.$this->registrationId.'/cancellation"', 'name="idempotencyKey"',
            'Your seat is released, and everything you paid is refunded to the payment method you used. What cannot go back that way is added to your credit.', 'Keep my registration'], false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId));

        $this->api->answer('POST', '/api/v1/eventRegistrations/'.$this->registrationId.'/cancel', 200, ['registration' => $this->registration('canceled'), 'givenBack' => C::money(3500), 'refundOrderId' => null]);
        $this->post('/registrations/'.$this->registrationId.'/cancellation', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('d', 32)])->assertRedirect('/registrations/'.$this->registrationId);

        $call = $this->api->callsTo('POST', '/api/v1/eventRegistrations/'.$this->registrationId.'/cancel')[0];
        $this->assertSame(str_repeat('d', 32), $call['headers']['Idempotency-Key'] ?? null);
        $after = $this->get('/registrations/'.$this->registrationId)->assertOk();
        $after->assertSeeInOrder(['Your registration is canceled. $35.00 is being refunded to the payment method you used.', 'This registration is canceled.'], false);
        $after->assertDontSee('Cancel my registration</summary>', false);
        $after->assertDontSee('to your card', false);
    }

    /**
     * @return array<string, array{0: ?int, 1: ?int, 2: string}>
     */
    public static function givenBackAndCredit(): array
    {
        return [
            'credit alone' => [null, 3500, 'Your registration is canceled. $35.00 was added to your credit. It shows on your Billing page.'],
            'a refund and credit' => [2000, 1500, 'Your registration is canceled. $20.00 is being refunded to the payment method you used. $15.00 was added to your credit. It shows on your Billing page.'],
            'nothing' => [null, null, 'Your registration is canceled.'],
        ];
    }

    #[DataProvider('givenBackAndCredit')]
    public function test_after_a_cancel_the_page_says_what_is_refunded_and_what_was_added_to_the_credit_as_the_server_answered(?int $givenBack, ?int $credit, string $words): void
    {
        $this->holdToken('manageRegistration');
        $back = $givenBack === null ? null : C::money($givenBack);
        $held = $credit === null ? null : C::money($credit);
        $this->api->answer('POST', '/api/v1/eventRegistrations/'.$this->registrationId.'/cancel', 200, [
            'registration' => $this->registration('canceled'), 'givenBack' => $back, 'refundOrderId' => null, 'heldAsCredit' => $held,
            'canceled' => [['registrationId' => $this->registrationId, 'eventTitle' => 'Sample class', 'givenBack' => $back, 'refundOrderId' => null, 'heldAsCredit' => $held]],
        ]);

        $this->post('/registrations/'.$this->registrationId.'/cancellation', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('f', 32)])->assertRedirect('/registrations/'.$this->registrationId)
            ->assertSessionHas('admin.done', $words);
    }

    public function test_the_registrations_page_says_what_is_given_back_by_the_registrations_own_full_refund_not_the_events(): void
    {
        $this->holdToken('manageRegistration');
        $starts = CarbonImmutable::now('UTC')->addHours(5)->startOfMinute();
        $terms = ['cancelHoursBefore' => 24, 'refundPercentAfter' => 0, 'fullRefundUntil' => $starts->subHours(24)->format('Y-m-d\TH:i:s\Z'), 'registrationClosesAt' => null];
        $this->api->answer('GET', '/api/v1/eventRegistrations/'.$this->registrationId, 200, ['etag' => '"rd8a43359c2aef49430fd57c969e6ad0c"', ...$this->registration('confirmed'), 'fullRefundUntil' => $starts->format('Y-m-d\TH:i:s\Z')])
            ->answer('GET', '/api/v1/events/'.$this->eventId, 200, C::event('event', 'Sample class', $starts->toDateTimeImmutable(), ['terms' => $terms]))
            ->answer('GET', '/api/v1/eventRegistrations/'.$this->registrationId, 200, ['etag' => '"rd8a43359c2aef49430fd57c969e6ad0c"', ...$this->registration('confirmed'), 'fullRefundUntil' => $terms['fullRefundUntil']])
            ->answer('GET', '/api/v1/events/'.$this->eventId, 200, C::event('event', 'Sample class', $starts->toDateTimeImmutable(), ['terms' => $terms]));

        $this->get('/registrations/'.$this->registrationId)->assertOk()->assertSee('Your seat is released, and everything you paid is refunded to the payment method you used. What cannot go back that way is added to your credit.', false);
        $this->get('/registrations/'.$this->registrationId)->assertOk()->assertSee('It is too close to the start for anything to be refunded.', false);
    }

    public function test_the_registrations_page_says_what_of_a_canceled_registration_is_not_refunded_yet_and_nothing_where_none_is(): void
    {
        $this->holdToken('manageRegistration');
        $this->api->answer('GET', '/api/v1/eventRegistrations/'.$this->registrationId, 200, ['etag' => '"ree9399931a9986bc2747330eaeae9096"', ...$this->registration('canceled'), 'refundOwed' => C::money(2500)])
            ->answer('GET', '/api/v1/eventRegistrations/'.$this->registrationId, 200, ['etag' => '"ree9399931a9986bc2747330eaeae9096"', ...$this->registration('canceled'), 'refundOwed' => null]);
        $this->scriptEvent();

        $this->get('/registrations/'.$this->registrationId)->assertOk()->assertSee('<p data-testid="manageRefundOwed">$25.00 not refunded yet. The treasurer will refund it.</p>', false);
        $this->scriptEvent();
        $this->get('/registrations/'.$this->registrationId)->assertOk()->assertDontSee('manageRefundOwed');
    }

    public function test_the_registrations_page_says_how_many_people_the_person_brings(): void
    {
        $this->holdToken('manageRegistration');
        $this->api->answer('GET', '/api/v1/eventRegistrations/'.$this->registrationId, 200, ['etag' => '"rd8a43359c2aef49430fd57c969e6ad0c"', ...$this->registration('confirmed'), 'guestCount' => 2]);
        $this->scriptEvent();

        $this->get('/registrations/'.$this->registrationId)->assertOk()->assertSeeInOrder(['Attendees', 'Sample Visitor', 'You and 2 people you are bringing']);
    }

    public function test_before_the_address_is_confirmed_the_registrations_page_names_nobody_and_still_cancels(): void
    {
        $this->holdToken('manageRegistration');
        $this->api->answer('GET', '/api/v1/eventRegistrations/'.$this->registrationId, 200, ['etag' => '"rd8a43359c2aef49430fd57c969e6ad0c"', ...$this->registration('confirmed'), 'person' => null]);
        $this->scriptEvent();

        $page = $this->get('/registrations/'.$this->registrationId)->assertOk();

        $page->assertSeeInOrder(['A seat at Sample class', ShowManagedRegistration::NAME_LATER, 'Cancel my registration']);
        $page->assertDontSee('Attendees');
    }

    public function test_the_registrations_page_draws_its_messages_newest_first_and_sends_one_in_place_with_its_key(): void
    {
        $this->holdToken('manageRegistration');
        $message = static fn (string $word, ?array $writtenBy, string $writtenAs, string $text): array => ['id' => A::id($word), 'etag' => '"r'.md5($word).'"', 'eventRegistrationId' => A::id('r'), 'writtenBy' => $writtenBy, 'writtenByIntegrationKey' => null,
            'writtenAs' => $writtenAs, 'arrivedBy' => 'portal', 'text' => $text, 'attachmentsDropped' => 0, 'createdAt' => A::MOMENT];
        $this->api->answer('GET', '/api/v1/eventRegistrations/'.$this->registrationId, 200, ['etag' => '"rd8a43359c2aef49430fd57c969e6ad0c"', ...$this->registration('confirmed'), 'mayMessage' => true, 'messageCount' => 2,
            'included' => ['messages' => A::list([$message('answer', null, 'instructor', 'Parking is free.'), $message('question', A::personSummary('visitor', 'Sample Visitor'), 'student', 'Is parking free?')])],
            'includable' => ['messages'], 'includeWaiting' => []]);
        $this->scriptEvent();

        $page = $this->get('/registrations/'.$this->registrationId)->assertOk();

        $page->assertSeeTextInOrder(['Messages', 'Instructor', 'Parking is free.', 'You', 'Is parking free?', 'Your message', 'Send']);
        $page->assertSee('data-mh-target="manageMessages"', false);
        $this->assertSame('messages', $this->api->callsTo('GET', '/api/v1/eventRegistrations/'.$this->registrationId)[0]['query']['include'] ?? null);
        $this->api->answer('POST', '/api/v1/eventRegistrations/'.$this->registrationId.'/messages', 201, $message('sent', A::personSummary('visitor', 'Sample Visitor'), 'student', 'Thank you.'));
        $this->post('/registrations/'.$this->registrationId.'/messages', ['idempotencyKey' => str_repeat('e', 32), 'text' => 'Thank you.'])->assertRedirect('/registrations/'.$this->registrationId);
        $sends = $this->api->callsTo('POST', '/api/v1/eventRegistrations/'.$this->registrationId.'/messages');
        $this->assertSame([['text' => 'Thank you.'], str_repeat('e', 32)], [$sends[0]['body'], $sends[0]['headers']['Idempotency-Key'] ?? null]);
    }

    public function test_once_the_time_for_messages_has_passed_the_registrations_page_says_so_and_draws_no_send(): void
    {
        $this->holdToken('manageRegistration');
        $this->api->answer('GET', '/api/v1/eventRegistrations/'.$this->registrationId, 200, ['etag' => '"rd8a43359c2aef49430fd57c969e6ad0c"', ...$this->registration('confirmed'), 'mayMessage' => false, 'mayMessageUntil' => '2020-01-15T09:30:00Z', 'messageCount' => 1,
            'included' => ['messages' => A::list([['id' => A::id('answer'), 'etag' => '"r1"', 'eventRegistrationId' => A::id('r'), 'writtenBy' => null, 'writtenByIntegrationKey' => null,
                'writtenAs' => 'instructor', 'arrivedBy' => 'portal', 'text' => 'See you there.', 'attachmentsDropped' => 0, 'createdAt' => A::MOMENT]])],
            'includable' => ['messages'], 'includeWaiting' => []]);
        $this->scriptEvent();

        $this->get('/registrations/'.$this->registrationId)->assertOk()->assertSeeText('Messages closed Wed 15 Jan.')->assertDontSee('data-testid="manageMessageForm"', false);
    }

    public function test_a_refused_cancel_comes_back_in_the_servers_words_with_the_box_open(): void
    {
        $this->holdToken('manageRegistration');
        $this->api->answer('POST', '/api/v1/eventRegistrations/'.$this->registrationId.'/cancel', 409, A::refusal('paymentUnderWay', 'The payment for this is still going through. Try again in a minute.'));
        $this->post('/registrations/'.$this->registrationId.'/cancellation', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('d', 32)])->assertRedirect('/registrations/'.$this->registrationId);
        $this->api->answer('GET', '/api/v1/eventRegistrations/'.$this->registrationId, 200, $this->registration('confirmed'));
        $this->scriptEvent();

        $page = (string) $this->get('/registrations/'.$this->registrationId)->assertOk()->getContent();

        $this->assertStringContainsString('The payment for this is still going through. Try again in a minute.', $page);
        $this->assertMatchesRegularExpression('#<details[^>]*\bopen\b#', $page, 'The box is drawn open.');
    }

    public function test_the_registrations_page_says_what_depends_on_it_and_cancels_both(): void
    {
        $this->holdToken('manageRegistration');
        $laterStarts = CarbonImmutable::now('UTC')->addDays(14);
        $later = ['id' => A::id('router'), 'etag' => '"r704b8c77c8e5ecf51f3b58dbc1ad4a00"', 'event' => ['id' => A::id('routerEvent'), 'etag' => '"r7808758dfc40619eab496fdfb7fce0dd"', 'name' => 'Router Table'], 'startsOn' => $laterStarts->format('Y-m-d')];
        $this->api->answer('GET', '/api/v1/eventRegistrations/'.$this->registrationId, 200, ['etag' => '"rd8a43359c2aef49430fd57c969e6ad0c"', ...$this->registration('confirmed'), 'heldUp' => [$later]]);
        $this->scriptEvent();

        $this->get('/registrations/'.$this->registrationId)->assertOk()->assertSeeInOrder([
            'Your registration for Router Table on '.$laterStarts->format('l, F j').' depends on this one.',
            'name="cancelLater" value="1"', 'Canceling this one also cancels your registration for Router Table on '.$laterStarts->format('l, F j').'.', 'Cancel both</button>',
        ], false);

        $this->api->answer('GET', '/api/v1/eventRegistrations/'.$this->registrationId, 200, ['etag' => '"rd8a43359c2aef49430fd57c969e6ad0c"', ...$this->registration('confirmed'), 'heldUp' => [$later]]);
        $this->api->answer('POST', '/api/v1/eventRegistrations/'.$this->registrationId.'/cancel', 200, ['registration' => $this->registration('canceled'), 'givenBack' => null, 'refundOrderId' => null]);
        $this->post('/registrations/'.$this->registrationId.'/cancellation', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('e', 32), 'cancelLater' => '1'])->assertRedirect('/registrations/'.$this->registrationId)
            ->assertSessionHas('admin.done', 'Your registration is canceled. Your registration for Router Table on '.$laterStarts->format('l, F j').' is canceled too.');

        $call = $this->api->callsTo('POST', '/api/v1/eventRegistrations/'.$this->registrationId.'/cancel')[0];
        $this->assertSame(['cancelLater' => true], $call['body']);
        $this->assertSame(str_repeat('e', 32), $call['headers']['Idempotency-Key'] ?? null);
    }

    public function test_once_the_event_has_started_the_page_says_it_is_too_late_and_offers_no_cancel(): void
    {
        $this->holdToken('manageRegistration');
        $started = CarbonImmutable::now('UTC')->subHour();
        $this->api->answer('GET', '/api/v1/eventRegistrations/'.$this->registrationId, 200, $this->registration('confirmed', $started->format('Y-m-d\TH:i:s\Z')));
        $this->scriptEvent($started);

        $this->get('/registrations/'.$this->registrationId)->assertOk()->assertSee(ShowManagedRegistration::TOO_LATE)->assertDontSee('Cancel my registration</summary>', false);
    }

    public function test_the_page_offers_no_cancel_where_the_server_says_it_may_not_be_canceled(): void
    {
        $this->holdToken('manageRegistration');
        $registration = ['etag' => '"rd8a43359c2aef49430fd57c969e6ad0c"', ...$this->registration('confirmed'), 'mayCancel' => false];
        $this->api->answer('GET', '/api/v1/eventRegistrations/'.$this->registrationId, 200, $registration);
        $this->scriptEvent();

        $this->get('/registrations/'.$this->registrationId)->assertOk()->assertDontSee('Cancel my registration</summary>', false)->assertDontSee(ShowManagedRegistration::TOO_LATE);
    }

    public function test_with_no_token_the_registrations_page_says_to_open_the_link_again_and_calls_nothing(): void
    {
        $this->get('/registrations/'.$this->registrationId)->assertOk()->assertSee('Open that link again');
        $this->post('/registrations/'.$this->registrationId.'/cancellation', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('d', 32)])->assertRedirect('/registrations/'.$this->registrationId);

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/eventRegistrations/'.$this->registrationId));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/eventRegistrations/'.$this->registrationId.'/cancel'));
    }

    public function test_a_registration_the_server_no_longer_gives_says_so_and_to_open_the_link_again(): void
    {
        $this->holdToken('manageRegistration');
        $this->api->answer('GET', '/api/v1/eventRegistrations/'.$this->registrationId, 401, A::refusal('noCredential', 'This link has stopped working.'));

        $this->get('/registrations/'.$this->registrationId)->assertOk()->assertSeeInOrder(['This link has stopped working.', 'Open that link again'], false);
    }

    public function test_the_address_page_names_nobody_says_what_the_press_does_and_once_pressed_says_what_it_gave(): void
    {
        $this->holdToken('confirmRegistrationAddress');

        $page = $this->get('/registrations/'.$this->registrationId.'/addressConfirmation');

        $page->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $page->assertSeeInOrder(['Confirm your email address', 'Press the button to show that this email address is yours. If you did not register for a class, do nothing: someone typed your address by mistake.', 'action="http://localhost/registrations/'.$this->registrationId.'/addressConfirmation"', 'Confirm my email address</button>'], false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/eventRegistrations/'.$this->registrationId), 'It reads nothing.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/eventRegistrations/'.$this->registrationId.'/confirmAddress'), 'Opening it changes nothing.');

        $this->api->answer('POST', '/api/v1/eventRegistrations/'.$this->registrationId.'/confirmAddress', 200, ['confirmedAt' => A::MOMENT, 'account' => 'created']);
        $this->post('/registrations/'.$this->registrationId.'/addressConfirmation')->assertRedirect('/registrations/'.$this->registrationId.'/addressConfirmation');

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/eventRegistrations/'.$this->registrationId.'/confirmAddress'));
        $done = $this->get('/registrations/'.$this->registrationId.'/addressConfirmation')->assertOk();
        $done->assertSeeInOrder([ConfirmAddress::DONE, 'You can now sign in with a link sent to this address.', 'Send me a sign-in link'], false);
        $done->assertDontSee('Confirm my email address</button>', false);
    }

    /**
     * What the page says for each answer of the press.
     *
     * @return array<string, array{0: array<string, mixed>, 1: list<string>, 2: string}>
     */
    public static function outcomes(): array
    {
        return [
            'linked' => [['confirmedAt' => A::MOMENT, 'account' => 'linked'], [ConfirmAddress::DONE, 'This registration is now on the account you already had. Details typed with it were not copied to your account. To add them, or a child registered with you, ask an admin. If the class asks you to sign an agreement, sign it after you sign in.', '>Sign in</a>'], 'Send me a sign-in link'],
            'not linked' => [['confirmedAt' => A::MOMENT, 'account' => 'notLinked'], [ConfirmAddress::DONE, 'To change or cancel this registration, use the link in your confirmation email.'], 'data-testid="confirmAddressSignIn"'],
        ];
    }

    /**
     * @param  array<string, mixed>  $answer  What the press answers.
     * @param  list<string>  $seen  What the page says, in order.
     * @param  string  $unseen  What it does not say.
     */
    #[DataProvider('outcomes')]
    public function test_once_pressed_the_page_says_what_the_server_answered_it_gave(array $answer, array $seen, string $unseen): void
    {
        $this->holdToken('confirmRegistrationAddress');
        $this->api->answer('POST', '/api/v1/eventRegistrations/'.$this->registrationId.'/confirmAddress', 200, $answer);

        $this->post('/registrations/'.$this->registrationId.'/addressConfirmation')->assertRedirect('/registrations/'.$this->registrationId.'/addressConfirmation');

        $page = $this->get('/registrations/'.$this->registrationId.'/addressConfirmation')->assertOk();
        $page->assertSeeInOrder($seen, false);
        $page->assertDontSee($unseen, false);
        $page->assertDontSee('Confirm my email address</button>', false);
    }

    public function test_an_address_the_server_proved_nothing_for_is_refused_and_never_said_to_be_confirmed(): void
    {
        $this->holdToken('confirmRegistrationAddress');
        $this->api->answer('POST', '/api/v1/eventRegistrations/'.$this->registrationId.'/confirmAddress', 200, ['confirmedAt' => null, 'account' => 'notLinked']);

        $this->post('/registrations/'.$this->registrationId.'/addressConfirmation')->assertRedirect('/registrations/'.$this->registrationId.'/addressConfirmation')->assertSessionMissing(AdminFeedback::DONE);

        $page = $this->get('/registrations/'.$this->registrationId.'/addressConfirmation')->assertOk();
        $page->assertSeeInOrder(['role="alert"', 'Your email address was not confirmed: it is no longer the address this registration was made with.', 'Confirm my email address</button>'], false);
        $page->assertDontSee(ConfirmAddress::DONE, false);
    }

    public function test_a_refused_press_is_drawn_in_the_servers_words_above_the_button(): void
    {
        $this->holdToken('confirmRegistrationAddress');
        $this->api->answer('POST', '/api/v1/eventRegistrations/'.$this->registrationId.'/confirmAddress', 403, A::refusal('permissionMissing', 'This link cannot do that.', [], 'events.eventRegistration.mine.confirmAddress'));

        $this->post('/registrations/'.$this->registrationId.'/addressConfirmation')->assertRedirect('/registrations/'.$this->registrationId.'/addressConfirmation');

        $this->get('/registrations/'.$this->registrationId.'/addressConfirmation')->assertOk()->assertSeeInOrder(['This link cannot do that.', 'Confirm my email address</button>'], false);
    }

    public function test_with_no_token_the_address_page_says_to_press_the_button_in_the_email_again_and_the_press_sends_nothing(): void
    {
        $page = (string) $this->get('/registrations/'.$this->registrationId.'/addressConfirmation')->assertOk()->assertSee('Press that button again.')->getContent();
        $this->assertStringNotContainsString('<form', (string) strstr((string) strstr($page, '<main'), '</main>', true), 'The page draws no form; the header\'s theme menu is the shell\'s.');
        $this->post('/registrations/'.$this->registrationId.'/addressConfirmation')->assertRedirect('/registrations/'.$this->registrationId.'/addressConfirmation');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/eventRegistrations/'.$this->registrationId.'/confirmAddress'));
    }

    /**
     * What the exchange of a link answers.
     *
     * @param  string  $type  The link's type.
     * @return array<string, mixed>
     */
    private function exchanged(string $type): array
    {
        return ['token' => self::LINK_TOKEN, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 900), 'type' => $type, 'recordId' => $this->registrationId];
    }

    /**
     * Keep a link's token in this browser's session, as the landing keeps it.
     *
     * @param  string  $type  The link's type.
     */
    private function holdToken(string $type): void
    {
        $this->withSession([LinkTokens::SESSION => [$type.' '.$this->registrationId => ['token' => self::LINK_TOKEN, 'type' => $type, 'recordId' => $this->registrationId, 'expiresAt' => time() + 900]]]);
    }

    /**
     * Script readEvent's answer for the registration's event: one meeting, two hours long.
     *
     * @param  ?CarbonImmutable  $starts  When it starts; a week from now where null.
     */
    private function scriptEvent(?CarbonImmutable $starts = null): void
    {
        $starts ??= CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->api->answer('GET', '/api/v1/events/'.$this->eventId, 200, C::event('event', 'Sample class', $starts));
    }

    /**
     * The registration as the link's read answers it: who registered it left out.
     *
     * @param  string  $state  Its state.
     * @param  ?string  $mayCancelUntil  When its first meeting starts, as the server gives it; null for none.
     * @return array<string, mixed>
     */
    private function registration(string $state, ?string $mayCancelUntil = null): array
    {
        return [
            'id' => $this->registrationId,
            'etag' => '"re76e320c83437fd074607c89ea4fd5c2"', 'event' => ['id' => $this->eventId, 'etag' => '"rdae3e5d2d48a4dde0e1b57edde691858"', 'name' => 'Sample class'],
            'person' => A::personSummary('visitor', 'Sample Visitor'), 'registeredBy' => null, 'registeredByIntegrationKey' => null,
            'state' => $state, 'priceFor' => 'nonmember', 'price' => C::money(3500), 'invoiceId' => A::id('invoice'), 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT,
            'canceledAt' => $state === 'canceled' ? A::MOMENT : null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null,
            'fullRefundUntil' => null,
            'mayCancel' => $state !== 'canceled' && ($mayCancelUntil === null || new \DateTimeImmutable($mayCancelUntil) > new \DateTimeImmutable),
            'eventStartsAt' => $mayCancelUntil, 'mayCancelUntil' => $mayCancelUntil, 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'heldUp' => [], 'noShow' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
        ];
    }
}
