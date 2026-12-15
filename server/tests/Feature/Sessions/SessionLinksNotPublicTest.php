<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Catalogue\Area;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\CalendarFeeds\CalendarFeedFiles;
use App\Services\Registrations\RegistrationNotices;
use App\Services\SessionListings\SessionListingContent;
use App\Services\Sessions\SessionsSearchSource;
use App\Support\Search\SearchHit;
use App\Support\SessionListings\ListingRun;
use Illuminate\Support\Facades\DB;

/**
 * The links a session lists of its own are never public (docs/design.md EVT-11): the calendar's list to a visitor
 * and to a member not registered, the public calendar feed and a registrant's own feed, the text an outside
 * listing posts, what search keeps and the lines it answers, every notice of a registration and every hook the
 * outbox holds carry none of them, while the person registered reads them on the session.
 */
final class SessionLinksNotPublicTest extends InstructorSessionActsTestCase
{
    /** An address no other test sets, so finding it anywhere is this test's link. */
    private const string URL = 'https://slides.example.com/never-public-';

    public function test_no_list_feed_listing_search_notice_or_hook_carries_an_event_s_links(): void
    {
        [$session, $teacher] = $this->taughtSession();
        $url = self::URL.bin2hex(random_bytes(4));
        [$adminPerson, $admin] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $hooks = (int) DB::table('hook_outbox')->max('id');
        $this->setLinks($session, [['title' => 'Slides', 'description' => '', 'url' => $url]], $admin)->assertStatus(200);
        $registrant = $this->member(null);
        $registration = $this->registered($session, $registrant);
        $asRegistrant = $this->signedIn(person: $registrant)[1];
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $asRegistrant)->assertStatus(200)->assertJsonPath('links.0.url', $url);
        // A change of the session goes out as a hook, and a notice tells the person registered.
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, ['note' => 'Bring closed-toe shoes.'], $admin)->assertStatus(200);
        $notices = $this->app->make(RegistrationNotices::class);
        $this->assertTrue($notices->send(RegistrationNotices::REGISTERED, $registration->public_id));
        $this->assertTrue($notices->send(RegistrationNotices::CHANGED, $registration->public_id));

        $carried = [
            'the calendar to a visitor' => $this->listedItem($session, []),
            'the calendar to a member not registered' => $this->listedItem($session, $this->signedIn(person: $this->member(null))[1]),
            'the public feed' => $this->app->make(CalendarFeedFiles::class)->publicFeed(null)->text(),
            'the registrant\'s feed' => $this->app->make(CalendarFeedFiles::class)->personFeed($registrant)->text(),
            'an outside listing' => json_encode($this->app->make(SessionListingContent::class)->of(new ListingRun($session, [$session], false, false)), JSON_THROW_ON_ERROR),
            'what search keeps' => json_encode($this->app->make(SessionsSearchSource::class)->getDocuments([$session->public_id]), JSON_THROW_ON_ERROR),
            'the lines search answers' => json_encode($this->app->make(SessionsSearchSource::class)->listLines($this->callers->caller($adminPerson), [new SearchHit($session->public_id)]), JSON_THROW_ON_ERROR),
            'the notices' => json_encode(array_map(static fn (array $sent): array => [$sent['key'], $sent['target']->parameters], $this->notifier->sent), JSON_THROW_ON_ERROR),
            'the hooks' => json_encode(DB::table('hook_outbox')->where('id', '>', $hooks)->get(), JSON_THROW_ON_ERROR),
        ];
        $this->assertStringContainsString('"session.changed"', $carried['the hooks'], 'The change went out as a hook.');
        $this->assertStringContainsString(RegistrationNotices::CHANGED, $carried['the notices'], 'The notices were sent.');
        $this->assertStringContainsString($session->public_id, $carried['what search keeps'], 'Search keeps the event.');
        $this->assertStringContainsString($session->public_id, $carried['the lines search answers'], 'Search answers the event to an admin, the one who finds sessions.');
        foreach ($carried as $where => $text) {
            $this->assertStringNotContainsString('never-public-', str_replace('\\/', '/', $text), $where);
        }
    }

    /**
     * The calendar's list, as a caller reads it, holding the session, by its item for the session.
     *
     * @param  Session  $session  The session.
     * @param  array<string, string>  $as  The caller's headers; none for a visitor.
     */
    private function listedItem(Session $session, array $as): string
    {
        $items = (array) $this->callOperation('GET', '/api/v1/sessions?categoryId='.$this->category->id.'&limit=50', headers: $as)->assertStatus(200)->json('items');
        $found = array_values(array_filter($items, static fn (mixed $item): bool => is_array($item) && $item['id'] === $session->public_id));
        $this->assertCount(1, $found, 'The calendar lists the event.');
        $this->assertArrayNotHasKey('links', $found[0]);

        return json_encode($found[0], JSON_THROW_ON_ERROR);
    }
}
