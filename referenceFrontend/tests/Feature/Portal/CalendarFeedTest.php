<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Support\Calendar\CalendarShown;
use Illuminate\Contracts\Session\Session;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\MemoryLogger;

/**
 * The calendar feeds' two places on the pages (docs/design.md EVT-14, API-23, D200): the card "Your
 * calendar" on the registrations page, which makes the person's secret address through the dialog that
 * confirms it is them and shows it once, on the page that answers the press and in nothing kept after;
 * and the line "Add to your calendar" under the visitor's calendar alone, a link to the public feed at the
 * address the organization's read gives, with the category chosen, drawn again when the calendar is
 * redrawn in place, and not drawn where the organization could not be read.
 */
final class CalendarFeedTest extends PortalTestCase
{
    /** The address the server answers, holding its secret. */
    private const string ADDRESS = 'https://server.example.org/api/v1/people/somePerson/calendarFeed?secret=mhf_theSecretShownOnceAndNeverAgain0123456789';

    /** The public feed's address as the organization's read gives it, unlike any the frontend could build. */
    private const string FEED = 'https://feeds.example.org/public/calendar.ics';

    /** The secret alone, as it would be kept if any of the address were. */
    private const string SECRET = 'mhf_theSecretShownOnceAndNeverAgain0123456789';

    private MemoryLogger $log;

    /**
     * Keep the log in memory, so a test can look in it, and list nothing on the page but the card.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/eventRegistrations', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/eventWaitlistEntries', 200, A::list([]));
    }

    public function test_before_an_address_is_made_the_card_offers_the_button_and_shows_no_address(): void
    {
        $this->signInAsMember();

        $page = $this->get('/portal/registrations');

        self::assertPortalPage($page);
        $page->assertSeeInOrder([
            'Past and canceled',
            'data-testid="calendarFeed"', 'Your calendar',
            'action="'.route('portal.registrations.makeCalendarFeedAddress').'" novalidate data-testid="makeCalendarFeedAddressForm" aria-labelledby="calendarFeedTitle" data-mh-page>', 'name="_token"', 'class="btn mh-btn--soft">Get my calendar address</button>',
        ], false);
        $page->assertDontSee('data-testid="calendarFeedShownOnce"', false)->assertDontSee('This address is shown once.')->assertDontSee('/assets/copy.js', false);
        $this->assertCount(0, $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/calendarFeed/resetAddress'), 'Opening the page makes no address.');
    }

    public function test_the_address_is_made_after_the_dialog_confirms_it_is_you_and_is_shown_once_then_kept_nowhere(): void
    {
        $this->signInAsMember();

        $made = $this->sendThroughReauthentication('POST', '/api/v1/people/'.$this->personId.'/calendarFeed/resetAddress', 201, ['address' => self::ADDRESS, 'createdAt' => A::MOMENT],
            '/portal/registrations', 'POST', '/portal/registrations/calendarFeedAddress', [], 'makeCalendarFeedAddress', ['personId' => $this->personId]);

        self::assertPortalPage($made, 201);
        $made->assertSeeInOrder([
            'My registrations', 'Past and canceled',
            'data-testid="calendarFeedShownOnce"', 'Your calendar address',
            'value="'.e(self::ADDRESS).'" readonly',
            '<button type="button" class="btn" data-mh-copy="calendarFeedAddress" hidden>Copy</button>',
            'This address is shown once. A new one stops the old one.',
            'src="/assets/copy.js?v=',
        ], false);
        $made->assertDontSee('Get my calendar address');

        $this->assertNotSame([], $this->log->entries(), 'The log was written, so it is searched.');
        $this->assertStringNotContainsString(self::SECRET, (string) json_encode($this->log->entries()));
        $this->assertStringNotContainsString(self::SECRET, (string) json_encode($this->app->make(Session::class)->all()));
        $this->assertStringNotContainsString(self::SECRET, (string) $made->headers);
        $later = $this->get('/portal/registrations');
        $later->assertSee('Get my calendar address');
        $this->assertStringNotContainsString(self::SECRET, (string) $later->getContent());
    }

    public function test_the_dialog_is_drawn_on_the_registrations_page_before_any_address_is_made(): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/calendarFeed/resetAddress', 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());

        $this->from('/portal/registrations')->post('/portal/registrations/calendarFeedAddress')->assertRedirect('/portal/registrations');
        $page = $this->get('/portal/registrations');

        self::assertPortalPage($page);
        $page->assertSee('data-testid="confirmDialog"', false)->assertSee(A::REAUTHENTICATION_ACTION)
            ->assertSee('action="/portal/registrations/calendarFeedAddress"', false)
            ->assertDontSee('data-testid="calendarFeedShownOnce"', false);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/calendarFeed/resetAddress'), 'The one call was refused, and no address was made.');
    }

    public function test_a_refused_address_comes_back_to_the_card_in_the_servers_words(): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/calendarFeed/resetAddress', 403, A::refusal('permissionMissing', 'You may not make a calendar address.'));

        $this->from('/portal/registrations')->post('/portal/registrations/calendarFeedAddress')->assertRedirect();
        $page = $this->get('/portal/registrations');

        $page->assertSeeInOrder(['data-testid="calendarFeed"', 'data-testid="calendarFeedRefused"', 'You may not make a calendar address.', 'Get my calendar address'], false);
    }

    public function test_the_visitors_home_draws_the_line_to_the_organizations_feed_address_with_no_category(): void
    {
        $this->givePublicCalendar();

        $html = (string) $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('<p class="mh-calendar__more" data-testid="calendarFeedLine"><a href="'.self::FEED.'">Add to your calendar</a></p>', $html);
        $this->assertStringContainsString('data-testid="calendarFeedLine"', InPlace::part($html, CalendarShown::WHOLE), 'The line is inside the whole calendar.');
        $this->assertCount(0, $this->api->callsTo('GET', '/api/v1/calendarFeed'), 'The line is a link, and the frontend never reads the feed.');
    }

    public function test_with_a_category_chip_in_the_address_the_line_carries_its_category(): void
    {
        $this->givePublicCalendar();

        $this->get('/?category='.A::id('category'))->assertOk()
            ->assertSee('<a href="'.self::FEED.'?categoryId='.A::id('category').'">Add to your calendar</a>', false);
    }

    public function test_the_calendar_redrawn_in_place_carries_the_line_with_the_category_now_chosen(): void
    {
        $this->givePublicCalendar();

        $html = (string) $this->get('/?view=month&category='.A::id('category'), InPlace::read(CalendarShown::WHOLE))->assertOk()->getContent();

        $this->assertStringContainsString('<a href="'.self::FEED.'?categoryId='.A::id('category').'">Add to your calendar</a>', InPlace::part($html, CalendarShown::WHOLE));
    }

    public function test_no_line_is_drawn_where_the_organization_could_not_be_read(): void
    {
        $this->givePublicCalendar();
        $this->api->fallback('GET', '/api/v1/organization', 503, A::refusal('unavailable', 'The member system is busy.'));

        $this->get('/')->assertOk()->assertSee('data-testid="calendar"', false)->assertDontSee('data-testid="calendarFeedLine"', false);
    }

    public function test_the_members_home_draws_no_line(): void
    {
        $this->givePublicCalendar();
        $this->signInAsMember();

        $this->get('/portal')->assertOk()->assertSee('data-testid="calendar"', false)->assertDontSee('data-testid="calendarFeedLine"', false);
    }

    /**
     * The organization with its feed's address, and the calendar a visitor is shown: one category, and
     * nothing on it.
     */
    private function givePublicCalendar(): void
    {
        $this->api->fallback('GET', '/api/v1/organization', 200, ['calendarFeedAddress' => self::FEED] + A::organization('UTC'));
        $this->api->fallback('GET', '/api/v1/eventCategories', 200, A::list([C::listedCategory('category', 'Sample category')]));
        $this->api->fallback('GET', '/api/v1/events', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/mailingLists', 200, A::list([]));
    }
}
