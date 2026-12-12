<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * The Announcements card at the top of the member's home (docs/design.md MSG-12): the newest the server
 * gives the person, at most three, each its title, the day it starts and its body drawn with its marks, read in one
 * call for the current ones; no card where there is none, or where they cannot be read.
 */
final class HomeAnnouncementsTest extends PortalTestCase
{
    public function test_the_card_stands_at_the_top_with_the_three_newest_each_with_its_title_day_and_body_drawn_with_its_marks(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/announcements', 200, A::list([
            self::announcement('first', 'Shop closed Saturday', "The shop is closed for a *clean-up*.\n<script>alert(1)</script>", '2030-01-18T15:00:00Z'),
            self::announcement('second', 'Laser back', 'The laser is fixed. [Book it](https://example.org/laser)', '2030-01-16T15:00:00Z'),
            self::announcement('third', 'New class', '- Welding', '2030-01-15T15:00:00Z'),
        ]));

        $page = $this->get('/portal')->assertOk();

        $page->assertSeeInOrder(['data-testid="announcementsCard"', 'Announcements', 'Shop closed Saturday', 'Friday, January 18', '<em>clean-up</em>', '&lt;script&gt;alert(1)&lt;/script&gt;',
            'Laser back', '<a href="https://example.org/laser" rel="noopener noreferrer">Book it</a>', 'New class', '<li>Welding</li>', 'data-testid="calendar"'], false);
        $page->assertDontSee('January 10');
        $calls = $this->api->callsTo('GET', '/api/v1/announcements');
        $this->assertCount(1, $calls, 'The card is one call.');
        $this->assertSame(['status' => 'current', 'limit' => '3'], $calls[0]['query']);
    }

    public function test_one_announcement_is_drawn_alone(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/announcements', 200, A::list([self::announcement('first', 'Shop closed Saturday', 'Closed.', '2030-01-18T15:00:00Z')]));

        $page = (string) $this->get('/portal')->assertOk()->getContent();

        $this->assertSame(1, substr_count($page, 'data-testid="homeAnnouncement"'));
    }

    public function test_with_no_announcement_or_none_read_there_is_no_card(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/announcements', 200, A::list([]));
        $none = $this->get('/portal')->assertOk();
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/announcements', 503, A::refusal('unavailable', 'The member system is busy. Try again in a minute.'));
        $unread = $this->get('/portal')->assertOk();

        $none->assertDontSee('data-testid="announcementsCard"', false)->assertSee('data-testid="calendar"', false);
        $unread->assertDontSee('data-testid="announcementsCard"', false)->assertDontSee('The member system is busy.');
    }

    /**
     * An announcement as listAnnouncements answers it to a member: current, with neither who posted it nor
     * where it went.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $title  Its title.
     * @param  string  $body  Its body.
     * @param  string  $startsAt  When it starts, the day its card shows; it was posted days before.
     * @return array<string, mixed>
     */
    private static function announcement(string $word, string $title, string $body, string $startsAt): array
    {
        return ['id' => A::id($word), 'etag' => '"r5d1f0a3b6c2e4d7f8a9b0c1d2e3f4a5b"', 'title' => $title, 'body' => $body, 'status' => 'current', 'startsAt' => $startsAt, 'endsAt' => '2030-02-14T09:30:00Z', 'websiteVisibility' => 'signedIn', 'postedAt' => '2030-01-10T15:00:00Z'];
    }
}
