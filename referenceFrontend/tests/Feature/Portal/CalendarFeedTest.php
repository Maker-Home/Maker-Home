<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Support\Calendar\CalendarFeedLine;
use App\Support\Calendar\CalendarQuery;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\MemoryLogger;

/**
 * The calendar feeds' two places on the pages (docs/design.md EVT-14, API-23, D200): the card "Your
 * calendar" on the registrations page, which makes the person's secret address through the dialog that
 * confirms it is them and shows it once, on the page that answers the press and in nothing kept after;
 * and the line "Add to your calendar" that gives the public feed, with the category chosen.
 */
final class CalendarFeedTest extends PortalTestCase
{
    /** The address the server answers, holding its secret. */
    private const string ADDRESS = 'https://server.example.org/api/v1/people/somePerson/calendarFeed?secret=mhf_theSecretShownOnceAndNeverAgain0123456789';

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
        $this->assertCount(0, $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/calendarFeedAddresses'), 'Opening the page makes no address.');
    }

    public function test_the_address_is_made_after_the_dialog_confirms_it_is_you_and_is_shown_once_then_kept_nowhere(): void
    {
        $this->signInAsMember();

        $made = $this->sendThroughReauthentication('POST', '/api/v1/people/'.$this->personId.'/calendarFeedAddresses', 201, ['address' => self::ADDRESS, 'createdAt' => A::MOMENT],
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
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/calendarFeedAddresses', 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());

        $this->from('/portal/registrations')->post('/portal/registrations/calendarFeedAddress')->assertRedirect('/portal/registrations');
        $page = $this->get('/portal/registrations');

        self::assertPortalPage($page);
        $page->assertSee('data-testid="confirmDialog"', false)->assertSee(A::REAUTHENTICATION_ACTION)
            ->assertSee('action="/portal/registrations/calendarFeedAddress"', false)
            ->assertDontSee('data-testid="calendarFeedShownOnce"', false);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/calendarFeedAddresses'), 'The one call was refused, and no address was made.');
    }

    public function test_a_refused_address_comes_back_to_the_card_in_the_servers_words(): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/calendarFeedAddresses', 403, A::refusal('permissionMissing', 'You may not make a calendar address.'));

        $this->from('/portal/registrations')->post('/portal/registrations/calendarFeedAddress')->assertRedirect();
        $page = $this->get('/portal/registrations');

        $page->assertSeeInOrder(['data-testid="calendarFeed"', 'data-testid="calendarFeedRefused"', 'You may not make a calendar address.', 'Get my calendar address'], false);
    }

    public function test_the_public_line_gives_the_feed_and_the_category_chosen(): void
    {
        $views = $this->app->make(Factory::class);
        $server = 'https://server.example.org';
        $category = A::id('category');

        $everything = $views->make('public.calendarFeedLine', ['href' => CalendarFeedLine::href($server, CalendarQuery::fromQuery([]))])->render();
        $one = $views->make('public.calendarFeedLine', ['href' => CalendarFeedLine::href($server, CalendarQuery::fromQuery(['category' => $category]))])->render();

        $this->assertStringContainsString('<p class="mh-calendar__more" data-testid="calendarFeedLine"><a href="https://server.example.org/api/v1/calendarFeed">Add to your calendar</a></p>', $everything);
        $this->assertStringContainsString('<a href="https://server.example.org/api/v1/calendarFeed?categoryId='.$category.'">Add to your calendar</a>', $one);
        $this->assertCount(0, $this->api->callsTo('GET', '/api/v1/calendarFeed'), 'The line is a link, and the frontend never reads the feed.');
    }
}
