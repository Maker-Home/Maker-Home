<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Sessions\ShowSession;
use App\Http\Middleware\RespondToModal;
use App\Support\Admin\Sessions\ListingWords;
use Dom\Element;
use Dom\HTMLDocument;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * Where a session is posted, on the admins' screens (docs/design.md EVT-13, EVT-38, QUE-3), with the
 * client faked: the session's form's "Post to", ticked from each place's default for the type of session or
 * from the session's listings, and the choices it sends; the session's card "Posted to", with each status,
 * what to post by hand and the marks that redraw it; the posting defaults; and the task list "Listings to
 * post".
 */
final class SessionListingsScreensTest extends SessionsScreenTestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /** The session's page. */
    private const string PAGE = 'http://localhost/admin/sessions/'.self::EVENT;

    /** A place that posts a class and not a session by default. */
    private const string CHANNEL = 'PlaceChannelPlaceChan01';

    /** A place that posts a session and not a class by default. */
    private const string CALENDAR = 'PlaceCalendarPlaceCal01';

    /** A place that posts both by default. */
    private const string BOARD = 'PlaceBoardPlaceBoardP01';

    /** Another session, the first of a run. */
    private const string FIRST = 'EventFirstEventFirst01';

    /**
     * A place as listSessionPublishers answers it.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @param  bool  $class  Whether it posts a class by default.
     * @param  bool  $general  Whether it posts a session by default.
     * @return array<string, mixed>
     */
    private static function place(string $id, string $name, bool $class, bool $general): array
    {
        return ['id' => $id, 'etag' => '"rb36997a1d236dcfbb4361d66a41384ec"', 'name' => $name, 'defaults' => ['class' => $class, 'event' => $general]];
    }

    /**
     * Script the three places.
     */
    private function scriptPlaces(): void
    {
        $this->api->respond('GET', '/api/v1/sessionPublishers', 200, A::list([
            self::place(self::CHANNEL, 'Sample channel', true, false),
            self::place(self::CALENDAR, 'Sample calendar', false, true),
            self::place(self::BOARD, 'Sample board', true, true),
        ]));
    }

    /**
     * A listing as readSession answers it.
     *
     * @param  string  $id  Its place's id.
     * @param  string  $name  Its place's name.
     * @param  string  $status  Where it stands.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function listing(string $id, string $name, string $status, array $fields = []): array
    {
        return ['publisher' => ['id' => $id, 'etag' => '"rb36997a1d236dcfbb4361d66a41384ec"', 'name' => $name], 'posted' => true, 'status' => $status, 'due' => null, 'url' => null, 'postedAt' => null,
            'postedByIntegrationKey' => null, 'failure' => null, 'prepared' => null, ...$fields];
    }

    /**
     * What a listing that waits for a person says to post.
     *
     * @param  bool  $picture  Whether it carries the session's picture.
     * @return array<string, mixed>
     */
    private static function prepared(bool $picture): array
    {
        return ['title' => 'Safety class one', 'text' => "A first line.\nSign up on the site.", 'link' => 'http://localhost/sessions/'.self::EVENT,
            ...($picture ? ['picture' => ['url' => 'http://localhost/programs/'.self::PROGRAM.'/pictures/PicturePicturePicture1', 'mediaType' => 'image/png', 'width' => 640, 'height' => 360]] : [])];
    }

    /**
     * The ticks of a form, by the type of session they are for and the place's name, ticked or not.
     *
     * @param  string  $html  The form's page.
     * @param  string  $type  The type of session.
     * @return array<string, bool>
     */
    private static function ticks(string $html, string $type): array
    {
        $block = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-testid="listingTicks-'.$type.'"]');
        self::assertNotNull($block, 'The form draws the ticks for '.$type.'.');
        $ticks = [];
        foreach ($block->querySelectorAll('label.form-check') as $label) {
            $box = $label->querySelector('input');
            self::assertNotNull($box);
            $ticks[trim((string) $label->textContent)] = $box->hasAttribute('checked');
        }

        return $ticks;
    }

    /**
     * A new session of the Event program as its form sends it, its ticks as given.
     *
     * @param  array<string, mixed>  $listing  The ticks, by place.
     * @return array<string, mixed>
     */
    private static function created(array $listing): array
    {
        return [...self::startTyped(), 'idempotencyKey' => self::KEY, 'programId' => self::EVENT_PROGRAM, 'private' => '0', 'registration' => 'here',
            'place' => ['type' => ''], ...($listing === [] ? [] : ['listing' => $listing])];
    }

    /**
     * One place's fields as the new form draws them, with both types' ticks.
     *
     * @param  bool  $class  Its default for a class.
     * @param  bool  $general  Its default for a session.
     * @param  ?string  $generalTicked  The session's tick, '1' for ticked; null for not.
     * @return array<string, mixed>
     */
    private static function sentDestination(bool $class, bool $general, ?string $generalTicked): array
    {
        return ['shown' => ['event' => '1', 'class' => '1'], 'default' => ['class' => $class ? '1' : '0', 'event' => $general ? '1' : '0'],
            'posted' => $generalTicked === null ? ['class' => '1'] : ['event' => $generalTicked, 'class' => '1']];
    }

    public function test_a_new_sessions_ticks_start_as_each_places_default_for_an_event_and_for_a_class(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $this->scriptPlaces();

        $class = (string) $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk()->getContent();
        $this->scriptChoices();
        $this->scriptPlaces();
        $event = (string) $this->get('/admin/sessions/new?program='.self::EVENT_PROGRAM)->assertOk()->getContent();

        $this->assertSame(['Sample channel' => true, 'Sample calendar' => false, 'Sample board' => true], self::ticks($class, 'class'));
        $this->assertSame(['Sample channel' => false, 'Sample calendar' => true, 'Sample board' => true], self::ticks($event, 'event'));
        $this->assertStringNotContainsString('data-testid="listingTicks-event"', $class, 'The program is known, so only its type\'s ticks are drawn.');
        $this->assertStringContainsString(ListingWords::POSTED_WHEN_PUBLISHED, $class);
    }

    public function test_an_events_edit_form_ticks_each_place_as_its_listings_say(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $this->scriptPlaces();
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['listings' => [
            self::listing(self::BOARD, 'Sample board', 'notPosted', ['posted' => false]),
            self::listing(self::CALENDAR, 'Sample calendar', 'notPosted'),
        ]]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertSame(['Sample board' => false, 'Sample calendar' => true], self::ticks($html, 'class'));
        $this->assertStringNotContainsString('listingTicks-event', $html, 'A class is drawn the ticks of its own type.');
        $this->assertStringContainsString('name="listing['.self::BOARD.'][drawn]" value="0"', $html);
    }

    public function test_an_event_sessions_edit_weighs_each_tick_against_the_places_default_for_an_event(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $this->scriptPlaces();
        $session = self::managed(['listings' => [
            self::listing(self::CHANNEL, 'Sample channel', 'notPosted', ['posted' => false]),
            self::listing(self::CALENDAR, 'Sample calendar', 'notPosted'),
            self::listing(self::BOARD, 'Sample board', 'notPosted'),
        ]], ['type' => 'event', 'program' => ['id' => self::EVENT_PROGRAM, 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening'], 'title' => 'Open evening']);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $session);

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $form = self::editAsDrawn($html);
        $form['listing'][self::CHANNEL]['posted'] = ['event' => '1'];
        $this->patch(self::PAGE, $form)->assertSessionHas('admin.done', 'Session saved');

        $this->assertSame(['Sample channel' => false, 'Sample calendar' => true, 'Sample board' => true], self::ticks($html, 'event'));
        $this->assertStringNotContainsString('listingTicks-class', $html, 'An event\'s session is drawn the ticks of its own type.');
        $this->assertSame([['listingChoices' => [['publisherId' => self::CHANNEL, 'posted' => true]]]], array_column($this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'body'),
            'Sample channel, off for an event by default and on for a class, is sent ticked: it differs from its default for an event.');
    }

    public function test_a_new_event_sends_whole_only_the_places_whose_tick_differs_from_their_default(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 201, self::managed());

        $this->post('/admin/sessions', self::created([
            self::CHANNEL => self::sentDestination(true, false, '1'),
            self::CALENDAR => self::sentDestination(false, true, null),
            self::BOARD => self::sentDestination(true, true, '1'),
        ]))->assertRedirect(self::PAGE);

        $body = $this->api->callsTo('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions')[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame([['publisherId' => self::CHANNEL, 'posted' => true], ['publisherId' => self::CALENDAR, 'posted' => false]], $body['listingChoices']);
    }

    public function test_with_no_place_set_up_the_form_says_so_and_sends_no_choice(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $this->api->respond('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 201, self::managed());

        $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk()->assertSee(ListingWords::NO_PLACE)->assertDontSee('data-testid="listingTick"', false);
        $this->post('/admin/sessions', self::created([]))->assertRedirect(self::PAGE);

        $body = $this->api->callsTo('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions')[0]['body'];
        $this->assertIsArray($body);
        $this->assertArrayNotHasKey('listingChoices', $body);
    }

    public function test_a_repeats_form_leads_to_the_first_event_of_its_run_in_place_of_ticks(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['firstOfRunId' => self::FIRST, 'listings' => []]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSee('<a href="http://localhost/admin/sessions/'.self::FIRST.'">'.ListingWords::WITH_THE_FIRST.'</a>', false)->assertDontSee('data-testid="listingTick"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/sessionPublishers'));
    }

    public function test_a_person_who_may_not_read_the_places_is_told_so_and_the_form_reads_none(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptChoices();

        $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk()->assertSee(ListingWords::CANNOT_SEE)->assertDontSee('data-testid="listingTick"', false);

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/sessionPublishers'));
    }

    public function test_the_edit_form_sends_the_choices_only_where_a_tick_was_changed(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, self::managed());
        $drawn = ['title' => 'Safety class one', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'programId' => self::PROGRAM,
            'private' => '0', 'registration' => 'here', 'agreementsAsked' => '1', 'note' => ''];
        $form = [...$drawn, 'type' => 'class', 'drawn' => $drawn];
        $place = static fn (?string $ticked, string $drawnAs): array => ['shown' => ['class' => '1'], 'default' => ['class' => '1', 'event' => '0'], 'drawn' => $drawnAs,
            'posted' => $ticked === null ? [] : ['class' => $ticked]];

        $this->patch(self::PAGE, ['etag' => self::EVENT_TAG, ...$form, 'listing' => [self::CHANNEL => $place('1', '1'), self::BOARD => $place(null, '0')]])->assertSessionHas('admin.done', 'Nothing changed');
        $this->patch(self::PAGE, ['etag' => self::EVENT_TAG, ...$form, 'listing' => [self::CHANNEL => $place(null, '1'), self::BOARD => $place(null, '0')]])->assertSessionHas('admin.done', 'Session saved');

        $this->assertSame([['listingChoices' => [['publisherId' => self::CHANNEL, 'posted' => false], ['publisherId' => self::BOARD, 'posted' => false]]]],
            array_column($this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'body'));
    }

    public function test_after_a_later_call_is_refused_the_ticks_are_drawn_as_the_event_now_has_them(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptChoices();
        $this->scriptPlaces();
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['listings' => [self::listing(self::BOARD, 'Sample board', 'notPosted')]]));
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, self::managed());
        $this->api->respond('PUT', '/api/v1/sessions/'.self::EVENT.'/payArrangement', 422, self::refused('currencyRefused', 'Give the amount in US dollars.', ['amount' => 'Give the amount in US dollars.']));
        $drawn = ['title' => 'Safety class one', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'programId' => self::PROGRAM,
            'private' => '0', 'registration' => 'here', 'agreementsAsked' => '1', 'note' => ''];
        $pay = ['drawn' => '', 'currency' => 'USD', 'type' => 'flat', 'flatAmount' => '75'];
        $board = ['shown' => ['class' => '1'], 'default' => ['class' => '1', 'event' => '0'], 'drawn' => '0', 'posted' => ['class' => '1']];

        $this->patch(self::PAGE, ['etag' => self::EVENT_TAG, ...$drawn, 'type' => 'class', 'drawn' => $drawn, 'listing' => [self::BOARD => $board], 'pay' => $pay])->assertRedirect(self::PAGE);

        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/sessions/'.self::EVENT.'/payArrangement'));
        $this->assertSame(['Sample board' => true], self::ticks((string) $this->get(self::PAGE)->assertOk()->getContent(), 'class'), 'Nothing typed is kept, so the tick is the session\'s.');
    }

    public function test_the_card_says_where_the_event_stands_at_each_place(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['state' => 'published', 'publishedAt' => self::at('-1 hour'), 'listings' => [
            self::listing(A::id('posted'), 'Posted place', 'posted', ['url' => 'https://example.org/listing/1', 'postedAt' => self::at('-1 hour')]),
            self::listing(A::id('pending'), 'Sending place', 'pending', ['due' => 'post']),
            self::listing(A::id('failed'), 'Failed place', 'failed', ['due' => 'post', 'failure' => 'The place did not answer.']),
            self::listing(A::id('canceled'), 'Canceled place', 'canceled'),
            self::listing(A::id('off'), 'Off place', 'notPosted', ['posted' => false]),
            self::listing(A::id('notyet'), 'Later place', 'notPosted'),
        ]]));

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowSession::LISTINGS);

        $statuses = array_map(static fn (Element $badge): string => (string) $badge->textContent, iterator_to_array(HTMLDocument::createFromString('<!doctype html><body>'.$card, LIBXML_NOERROR)->querySelectorAll('[data-testid="listingStatus"]')));
        $this->assertSame(['Posted', 'Sending', 'Failed', 'Canceled', 'Off', 'Not posted yet'], $statuses);
        $this->assertStringContainsString(ListingWords::POSTED_TO, $card);
        $this->assertStringContainsString('The place did not answer.', $card);
        $this->assertSame(1, substr_count($card, 'data-testid="listingView"'));
        $this->assertStringContainsString('href="https://example.org/listing/1" target="_blank" rel="noopener noreferrer"', $card);
    }

    public function test_a_listing_that_waits_shows_what_to_post_with_copy_and_the_mark_by_what_is_due(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['state' => 'published', 'publishedAt' => self::at('-1 hour'), 'listings' => [
            self::listing(self::CHANNEL, 'Sample channel', 'waiting', ['due' => 'post', 'prepared' => self::prepared(true)]),
            self::listing(self::CALENDAR, 'Sample calendar', 'waiting', ['due' => 'change', 'prepared' => self::prepared(false)]),
            self::listing(self::BOARD, 'Sample board', 'waiting', ['due' => 'cancel', 'prepared' => self::prepared(false)]),
        ]]));

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowSession::LISTINGS);

        $this->assertSame(3, substr_count($card, 'Waiting for you'));
        $this->assertStringContainsString('src="/programs/'.self::PROGRAM.'/pictures/PicturePicturePicture1" width="640" height="360"', $card);
        $this->assertStringContainsString('href="http://localhost/programs/'.self::PROGRAM.'/pictures/PicturePicturePicture1" download', $card);
        $this->assertSame(2, substr_count($card, ListingWords::NO_PICTURE));
        $this->assertSame(9, substr_count($card, 'data-testid="listingCopy">Copy</button>'));
        $this->assertStringContainsString('<button type="button" class="btn" data-mh-copy="listing-'.self::CHANNEL.'-text" hidden', $card);
        $this->assertStringContainsString('id="listing-'.self::CHANNEL.'-text" rows="5" readonly="" data-testid="listingText">A first line.'."\n".'Sign up on the site.</textarea>', $card);
        foreach ([self::CHANNEL => 'Mark as posted', self::CALENDAR => 'Mark as changed', self::BOARD => 'Mark as canceled'] as $place => $mark) {
            $this->assertStringContainsString('href="'.self::PAGE.'/listings/'.$place.'/posting" data-mh-modal="" data-mh-target="'.ShowSession::LISTING_MARKS.'" data-testid="markListing">'.$mark.'</a>', $card);
        }
    }

    public function test_on_a_canceled_event_every_field_is_closed_and_what_to_post_with_copy_is_not(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptPlaces();
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['state' => 'canceled', 'publishedAt' => self::at('-1 day'), 'listings' => [
            self::listing(self::BOARD, 'Sample board', 'waiting', ['due' => 'cancel', 'prepared' => self::prepared(false)]),
        ]], ['cancellation' => ['canceledAt' => self::at('-1 minute'), 'reason' => 'Ill.']]));

        $page = HTMLDocument::createFromString((string) $this->get(self::PAGE)->assertOk()->getContent(), LIBXML_NOERROR);
        $closed = static function (Element $element): bool {
            for ($at = $element->parentElement; $at !== null; $at = $at->parentElement) {
                if ($at->tagName === 'FIELDSET' && $at->hasAttribute('disabled')) {
                    return true;
                }
            }

            return false;
        };

        $copies = iterator_to_array($page->querySelectorAll('#'.ShowSession::LISTINGS.' [data-testid="listingCopy"], #'.ShowSession::LISTINGS.' textarea, #'.ShowSession::LISTINGS.' input'));
        $this->assertCount(6, $copies, 'Three Copy buttons, and the title, text and link to copy.');
        foreach ($copies as $copy) {
            $this->assertFalse($closed($copy), 'What to post, and Copy, stand under no closed fieldset.');
        }
        $this->assertStringContainsString('Mark as canceled', (string) $page->getElementById(ShowSession::LISTINGS)?->textContent);
        $fields = iterator_to_array($page->querySelectorAll('#'.ShowSession::FORM_ID.' [data-mh-record-section] [name]:not([type="hidden"])'));
        $this->assertNotSame([], $fields);
        foreach ($fields as $field) {
            $this->assertTrue($closed($field), 'Every field of a canceled session is closed: '.$field->getAttribute('name'));
        }
    }

    public function test_a_mark_opens_its_form_and_its_save_redraws_the_card_in_place_or_the_page_whole(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['state' => 'published', 'listings' => [
            self::listing(self::CALENDAR, 'Sample calendar', 'waiting', ['due' => 'change', 'prepared' => self::prepared(false)]),
        ]]));
        $marked = self::managed(['state' => 'published', 'listings' => [self::listing(self::CALENDAR, 'Sample calendar', 'posted', ['postedAt' => self::at('now')])]]);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/listings/'.self::CALENDAR.'/markPosted', 200, $marked);

        $form = $this->get(self::PAGE.'/listings/'.self::CALENDAR.'/posting')->assertOk();
        $this->call('PUT', self::PAGE.'/listings/'.self::CALENDAR.'/posting', ['etag' => self::EVENT_TAG, 'due' => 'change', 'url' => ' https://example.org/listing/2 '], [], [], InPlace::fromModal(self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE);
        $read = (string) $this->get(self::PAGE, InPlace::read(ShowSession::LISTINGS))->assertOk()->getContent();
        $this->put(self::PAGE.'/listings/'.self::CALENDAR.'/posting', ['etag' => self::EVENT_TAG, 'due' => 'change', 'url' => ''])->assertRedirect(self::PAGE);

        $form->assertSee('Mark as changed')->assertSee(ListingWords::URL)->assertSee('name="_method" value="PUT"', false)->assertSee('name="etag" value="'.e(self::EVENT_TAG).'"', false);
        InPlace::part($read, ShowSession::LISTINGS);
        $this->assertStringNotContainsString('data-testid="done"', $read);
        $this->assertSame([['url' => 'https://example.org/listing/2'], []], array_column($this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/listings/'.self::CALENDAR.'/markPosted'), 'body'));
    }

    public function test_a_mark_sends_the_events_tag_and_a_change_since_is_drawn_in_its_form_in_the_servers_words(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['state' => 'published', 'listings' => [
            self::listing(self::CALENDAR, 'Sample calendar', 'waiting', ['due' => 'change', 'prepared' => self::prepared(false)]),
        ]]));
        $posting = '/api/v1/sessions/'.self::EVENT.'/listings/'.self::CALENDAR.'/markPosted';
        $this->api->respond('POST', $posting, 412, A::refusal('changedSinceRead', self::CHANGED_SINCE));
        $form = self::PAGE.'/listings/'.self::CALENDAR.'/posting';

        $this->from($form)->put($form, ['etag' => self::EVENT_TAG, 'due' => 'change', 'url' => 'https://example.org/listing/3'])->assertRedirect($form);
        $again = (string) $this->get($form)->assertOk()->getContent();

        $this->assertSame(self::EVENT_TAG, $this->api->callsTo('POST', $posting)[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString(self::CHANGED_SINCE, $again);
        $this->assertStringContainsString('value="https://example.org/listing/3"', $again, 'What was typed is kept.');
    }

    public function test_the_marks_and_the_posting_defaults_are_drawn_disabled_for_a_person_who_may_not_manage_events(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['state' => 'published', 'listings' => [
            self::listing(self::CHANNEL, 'Sample channel', 'waiting', ['due' => 'post', 'prepared' => self::prepared(false)]),
        ]]));
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([self::managed()]));

        InPlace::assertDisabledIn(InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowSession::LISTINGS), 'markListing');
        InPlace::assertDisabledIn((string) $this->get('/admin/sessions')->assertOk()->getContent(), 'postingDefaults');
    }

    public function test_the_posting_defaults_open_in_a_modal_over_the_list_and_save_each_place_changed(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptPlaces();
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([self::managed()]));
        $this->api->respond('PUT', '/api/v1/sessionPublishers/'.self::CHANNEL.'/defaults', 200, self::place(self::CHANNEL, 'Sample channel', true, true));
        $this->api->respond('PUT', '/api/v1/sessionPublishers/'.self::BOARD.'/defaults', 200, self::place(self::BOARD, 'Sample board', false, false));

        $list = (string) $this->get('/admin/sessions')->assertOk()->getContent();
        $form = $this->get('/admin/sessions/postingDefaults')->assertOk();
        $drawn = [self::CHANNEL => ['class' => '1', 'event' => '0'], self::CALENDAR => ['class' => '0', 'event' => '1'], self::BOARD => ['class' => '1', 'event' => '1']];
        $tags = [self::CHANNEL => '"r00000000000000000000000000000001"', self::CALENDAR => '"r00000000000000000000000000000002"', self::BOARD => '"r00000000000000000000000000000003"'];
        $this->call('PUT', '/admin/sessions/postingDefaults', ['etag' => $tags, 'drawn' => $drawn, 'defaults' => [self::CHANNEL => ['class' => '1', 'event' => '1'], self::CALENDAR => ['event' => '1']]], [], [], InPlace::fromModal('http://localhost/admin/sessions'))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/sessions');

        $this->assertStringContainsString('href="http://localhost/admin/sessions/postingDefaults" data-mh-modal data-mh-target="listResults" data-testid="postingDefaults">'.ListingWords::DEFAULTS.'</a>', $list);
        $form->assertSee(ListingWords::DEFAULTS_LINE)->assertSeeInOrder(['Sample channel', ListingWords::CLASSES, ListingWords::GENERAL_EVENTS, 'Sample calendar', 'Sample board']);
        $this->assertSame([['class' => true, 'event' => true]], array_column($this->api->callsTo('PUT', '/api/v1/sessionPublishers/'.self::CHANNEL.'/defaults'), 'body'));
        $this->assertSame([['class' => false, 'event' => false]], array_column($this->api->callsTo('PUT', '/api/v1/sessionPublishers/'.self::BOARD.'/defaults'), 'body'));
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/sessionPublishers/'.self::CALENDAR.'/defaults'), 'A place left as drawn is not saved.');
        $this->assertSame([$tags[self::CHANNEL], $tags[self::BOARD]], [$this->api->callsTo('PUT', '/api/v1/sessionPublishers/'.self::CHANNEL.'/defaults')[0]['headers']['If-Match'] ?? null, $this->api->callsTo('PUT', '/api/v1/sessionPublishers/'.self::BOARD.'/defaults')[0]['headers']['If-Match'] ?? null], 'Each place is saved from its own tag.');
        $this->assertSame(ListingWords::DEFAULTS_SAVED, session('admin.done'));
    }

    public function test_the_posting_defaults_draw_each_places_tag_and_a_change_since_in_the_servers_words_keeping_the_tag_sent(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptPlaces();
        $this->api->respond('PUT', '/api/v1/sessionPublishers/'.self::CHANNEL.'/defaults', 412, A::refusal('changedSinceRead', self::CHANGED_SINCE));
        $page = 'http://localhost/admin/sessions/postingDefaults';
        $sent = '"r00000000000000000000000000000009"';
        $tagOf = static fn (string $html, string $place): string => preg_match('#name="etag\['.$place.'\]" value="([^"]*)"#', $html, $found) === 1 ? html_entity_decode($found[1]) : '';

        $first = (string) $this->get($page)->assertOk()->getContent();
        $this->from($page)->put('/admin/sessions/postingDefaults', ['etag' => [self::CHANNEL => $sent], 'drawn' => [self::CHANNEL => ['class' => '1', 'event' => '0']], 'defaults' => [self::CHANNEL => ['class' => '1', 'event' => '1']]])->assertRedirect($page);
        $again = (string) $this->get($page)->assertOk()->getContent();

        $this->assertSame(['"rb36997a1d236dcfbb4361d66a41384ec"', '"rb36997a1d236dcfbb4361d66a41384ec"'], [$tagOf($first, self::CHANNEL), $tagOf($first, self::BOARD)]);
        $this->assertSame($sent, $this->api->callsTo('PUT', '/api/v1/sessionPublishers/'.self::CHANNEL.'/defaults')[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString(self::CHANGED_SINCE, $again);
        $this->assertSame([$sent, '"rb36997a1d236dcfbb4361d66a41384ec"'], [$tagOf($again, self::CHANNEL), $tagOf($again, self::BOARD)], 'The refused place keeps the tag it sent; the others carry their own.');
    }

    public function test_an_item_of_the_listings_to_post_says_what_is_due_and_leads_to_the_events_card(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('GET', '/api/v1/taskLists/listingsToPost/tasks', 200, A::list([[
            'id' => A::id('item'),
            'etag' => '"r61219596f2b5bcb25f3efdd03af49ada"', 'taskListKey' => 'listingsToPost', 'record' => ['type' => 'sessionListing', 'id' => A::id('listing'), 'etag' => '"r1400656f5fb39522ad62c3341c923894"'], 'person' => null,
            'since' => self::at('-1 hour'), 'assignee' => null, 'assignedAt' => null, 'title' => null, 'count' => null, 'lastSeenAt' => null, 'lastResolution' => null, 'fingerprint' => null, 'reimbursementRequest' => null, 'accountingPosting' => null, 'violationReview' => null, 'notes' => [], 'securityEvent' => null, 'pluginId' => null, 'staleBackup' => null,
            'teachingOffer' => null, 'instructorApplication' => null, 'refundNotMade' => null, 'personEarning' => null, 'firstTerm' => null, 'sourceRoll' => null, 'unitToClear' => null,
            'sessionListing' => ['session' => ['id' => self::EVENT, 'etag' => '"rf815f4ffa007087c2c1dc75c4c78de70"', 'name' => 'Safety class one'], 'publisher' => ['id' => self::CALENDAR, 'etag' => '"rc3b0c58020cc63a2887cb90a629eb4f0"', 'name' => 'Sample calendar'], 'due' => 'change'],
        ]]));

        $page = $this->get('/admin/taskLists/listingsToPost')->assertOk();

        $page->assertSee('Listings to post')->assertSee('data-testid="itemEventListing">Safety class one: change at Sample calendar</span>', false);
        $page->assertSee('href="'.self::PAGE.'#'.ShowSession::LISTINGS.'" data-testid="itemLeadsTo">A listing to post</a>', false);
    }
}
