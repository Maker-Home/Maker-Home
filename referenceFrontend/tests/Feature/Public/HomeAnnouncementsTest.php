<?php

declare(strict_types=1);

namespace Tests\Feature\Public;

use App\ApiClient\ApiTransport;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The Announcements card above the calendar on the visitor's home (docs/design.md MSG-12): the newest the
 * server gives a visitor, which are those shown on the website, read in one call for the current ones,
 * each with its title, the day it starts and its body drawn with its marks; no card where there is
 * none. A call nothing scripts fails the test, so the home asks nothing else.
 */
final class HomeAnnouncementsTest extends TestCase
{
    /** The scripted API: the organization, the calendar and the lists open to the public, which are none. */
    private ScriptedApi $api;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = (new ScriptedApi)
            ->always('GET', '/api/v1/organization', 200, A::organization())
            ->always('GET', '/api/v1/eventCategories', 200, A::list([]))
            ->always('GET', '/api/v1/events', 200, A::list([]))
            ->always('GET', '/api/v1/areaBusyTimes', 200, A::list([]))
            ->always('GET', '/api/v1/mailingLists', 200, A::list([]));
        $this->app->instance(ApiTransport::class, $this->api);
    }

    public function test_a_visitor_sees_three_one_or_no_announcement_above_the_calendar_read_in_one_call(): void
    {
        $this->api->respond('GET', '/api/v1/announcements', 200, A::list([
            self::announcement('first', 'Open house Friday', 'Come see the *shop*.', '2030-01-18T15:00:00Z'),
            self::announcement('second', 'New classes', '- Welding', '2030-01-16T15:00:00Z'),
            self::announcement('third', 'Parking', 'Use the back lot.', '2030-01-15T15:00:00Z'),
        ]));
        $this->api->respond('GET', '/api/v1/announcements', 200, A::list([self::announcement('first', 'Open house Friday', 'Come see the shop.', '2030-01-18T15:00:00Z')]));
        $this->api->respond('GET', '/api/v1/announcements', 200, A::list([]));

        $three = $this->get('/')->assertOk();
        $this->asANewRequest();
        $one = (string) $this->get('/')->assertOk()->getContent();
        $this->asANewRequest();
        $none = $this->get('/')->assertOk();

        $three->assertSeeInOrder(['data-testid="announcementsCard"', 'Announcements', 'Open house Friday', 'Friday, January 18', '<em>shop</em>', 'New classes', '<li>Welding</li>', 'Parking', 'data-testid="calendar"'], false);
        $three->assertDontSee('January 10');
        $this->assertSame(1, substr_count($one, 'data-testid="homeAnnouncement"'));
        $none->assertDontSee('data-testid="announcementsCard"', false);
        $calls = $this->api->callsTo('GET', '/api/v1/announcements');
        $this->assertCount(3, $calls, 'One call a home.');
        foreach ($calls as $call) {
            $this->assertSame(['status' => 'current', 'limit' => '3'], $call['query']);
        }
    }

    /**
     * An announcement as listAnnouncements answers it to a visitor: current and shown on the website.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $title  Its title.
     * @param  string  $body  Its body.
     * @param  string  $startsAt  When it starts, the day its card shows; it was posted days before.
     * @return array<string, mixed>
     */
    private static function announcement(string $word, string $title, string $body, string $startsAt): array
    {
        return ['id' => A::id($word), 'etag' => '"r5d1f0a3b6c2e4d7f8a9b0c1d2e3f4a5b"', 'title' => $title, 'body' => $body, 'status' => 'current', 'startsAt' => $startsAt, 'endsAt' => '2030-02-14T09:30:00Z', 'websiteVisibility' => 'everyone', 'postedAt' => '2030-01-10T15:00:00Z'];
    }
}
