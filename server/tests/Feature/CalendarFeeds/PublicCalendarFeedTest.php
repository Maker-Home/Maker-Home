<?php

declare(strict_types=1);

namespace Tests\Feature\CalendarFeeds;

use App\Enums\Sessions\SessionRegistration;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionRepository;
use Carbon\CarbonImmutable;
use Database\Fixtures\SessionFixture;
use Tests\Support\FirstParty\MarkedFrontends;

/**
 * The public calendar feed (docs/design.md EVT-14, EVT-2, EVT-26, D216): an iCalendar file anyone reads,
 * with no credential, of the published sessions from 30 days back to 366 ahead, one entry a session, named by
 * the session's id; each with its title, times in UTC, status, place and the address
 * of its page, an online one with no link; a session for members by its title, times and status alone, to a
 * member too; a canceled session marked cancelled until it is over; no draft and no private session; filtered
 * by category where asked, and named for it; and an undeclared field refused.
 */
final class PublicCalendarFeedTest extends CalendarFeedsTestCase
{
    public function test_a_visitor_reads_every_published_event_one_entry_an_event_with_its_place_and_page(): void
    {
        $this->app->make(MarkedFrontends::class)->onFile('https://frontend.example.org/');
        $area = $this->ground->area('Sample workshop');
        $workshop = $this->sessions->event('Sample workshop night', [$this->category], SessionFixture::area($area), $this->at(5), ['registration' => SessionRegistration::None], 90);
        $online = $this->sessions->onlineClass($this->category, $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0)), $this->at(6));
        $draft = $this->sessions->event('Sample draft', [$this->category], SessionFixture::area($area), $this->at(7), ['registration' => SessionRegistration::None], publish: false);
        $private = $this->sessions->privateBooking($area, $this->category, $this->at(8));
        $farAhead = $this->sessions->event('Sample far ahead', [$this->category], SessionFixture::area($area), $this->at(370), ['registration' => SessionRegistration::None]);

        $response = $this->callOperation('GET', '/api/v1/calendarFeed')->assertStatus(200);

        $this->assertSame('text/calendar; charset=utf-8', $response->headers->get('Content-Type'));
        $file = (string) $response->getContent();
        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//MakerHome//Calendar feed//EN\r\nNAME:Organization name\r\nREFRESH-INTERVAL;VALUE=DURATION:PT1H\r\n", $file);
        $entries = self::entriesOf($file);
        $own = self::entriesOfSession($entries, $workshop->public_id);
        $this->assertSame([$workshop->public_id], array_keys($own));
        $first = $own[$workshop->public_id];
        $this->assertSame('Sample workshop night', $first['SUMMARY']);
        $this->assertSame(CarbonImmutable::instance($this->at(5))->format('Ymd\THis\Z'), $first['DTSTART']);
        $this->assertSame(CarbonImmutable::instance($this->at(5))->addMinutes(90)->format('Ymd\THis\Z'), $first['DTEND']);
        $this->assertSame(['CONFIRMED', $area->name, 'https://frontend.example.org/sessions/'.$workshop->public_id], [$first['STATUS'], $first['LOCATION'], $first['URL']]);
        $this->assertArrayHasKey('DTSTAMP', $first);
        $session = array_values(self::entriesOfSession($entries, $online->public_id));
        $this->assertCount(1, $session);
        $this->assertSame('Online', $session[0]['LOCATION']);
        $this->assertStringNotContainsString('meet.example.org', $file, 'An online event\'s link is in no feed.');
        foreach ([$draft, $private, $farAhead] as $left) {
            $this->assertSame([], self::entriesOfSession($entries, $left->public_id));
        }
    }

    public function test_an_event_for_members_is_given_by_its_title_times_and_status_alone_to_anyone_a_member_too(): void
    {
        $this->app->make(MarkedFrontends::class)->onFile('https://frontend.example.org');
        $social = $this->sessions->membersSocial($this->ground->area('Sample lounge'), $this->category, $this->at(3));
        [, $member] = $this->signedIn(person: $this->member());

        foreach ([[], $member] as $headers) {
            $entries = array_values(self::entriesOfSession(self::entriesOf((string) $this->callOperation('GET', '/api/v1/calendarFeed', headers: $headers)->assertStatus(200)->getContent()), $social->public_id));
            $this->assertCount(1, $entries);
            $this->assertSame(['UID', 'DTSTAMP', 'DTSTART', 'DTEND', 'SUMMARY', 'STATUS'], array_keys($entries[0]));
            $this->assertSame(['Members social', 'CONFIRMED'], [$entries[0]['SUMMARY'], $entries[0]['STATUS']]);
        }
    }

    public function test_a_canceled_event_is_marked_cancelled_until_it_is_over_and_the_span_is_30_days_back_and_366_ahead(): void
    {
        $area = $this->ground->area();
        $canceled = $this->sessions->event('Sample canceled', [$this->category], SessionFixture::area($area), $this->at(2), ['registration' => SessionRegistration::None]);
        $past = $this->sessions->event('Sample past', [$this->category], SessionFixture::area($area), $this->at(1), ['registration' => SessionRegistration::None]);
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($canceled, 'The room is closed.'));
        $read = fn (): array => self::entriesOf((string) $this->callOperation('GET', '/api/v1/calendarFeed')->assertStatus(200)->getContent());

        $this->assertSame('CANCELLED', array_values(self::entriesOfSession($read(), $canceled->public_id))[0]['STATUS']);
        $this->assertSame('CONFIRMED', array_values(self::entriesOfSession($read(), $past->public_id))[0]['STATUS']);
        $this->travelTo(CarbonImmutable::now()->addDays(20));
        $this->assertSame([], self::entriesOfSession($read(), $canceled->public_id), 'A canceled event leaves once it is over.');
        $this->assertCount(1, self::entriesOfSession($read(), $past->public_id), 'An event 19 days back is still in the span.');
        $this->travelTo(CarbonImmutable::now()->addDays(15));
        $this->assertSame([], self::entriesOfSession($read(), $past->public_id), 'An event more than 30 days back is not.');
    }

    public function test_the_feed_of_one_category_holds_its_events_alone_and_is_named_for_it(): void
    {
        $area = $this->ground->area();
        $other = $this->ground->category('Sample other category');
        $mine = $this->sessions->event('Sample, in; mine', [$this->category], SessionFixture::area($area), $this->at(4), ['registration' => SessionRegistration::None]);
        $theirs = $this->sessions->event('Sample theirs', [$other], SessionFixture::area($area), $this->at(5), ['registration' => SessionRegistration::None]);

        $file = (string) $this->callOperation('GET', '/api/v1/calendarFeed?categoryId='.$this->category->id)->assertStatus(200)->getContent();

        $this->assertStringContainsString("\r\nNAME:Organization name: {$this->category->name}\r\n", $file);
        $entries = self::entriesOf($file);
        $this->assertSame('Sample\, in\; mine', array_values(self::entriesOfSession($entries, $mine->public_id))[0]['SUMMARY'], 'A comma and a semicolon are escaped.');
        $this->assertSame([], self::entriesOfSession($entries, $theirs->public_id));
        $none = (string) $this->callOperation('GET', '/api/v1/calendarFeed?categoryId='.$this->ids->next()->value)->assertStatus(200)->getContent();
        $this->assertSame([], self::entriesOf($none), 'A category that does not exist holds no event.');
    }

    public function test_an_undeclared_field_and_a_category_id_of_the_wrong_shape_are_refused(): void
    {
        $this->callOperation('GET', '/api/v1/calendarFeed?from=today')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['from']]]);
        $this->callOperation('GET', '/api/v1/calendarFeed?categoryId=not-an-id')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['categoryId']]]);
    }
}
