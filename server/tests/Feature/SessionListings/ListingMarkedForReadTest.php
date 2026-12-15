<?php

declare(strict_types=1);

namespace Tests\Feature\SessionListings;

use App\Enums\Catalogue\Permission;
use App\Models\SessionListings\SessionListing;

/**
 * Marking a listing posted by hand (docs/design.md SEC-10, EVT-38): the caller is judged first, so a draft
 * session, to a caller who may edit sessions but not read every one, is refused for the permission to view
 * sessions before its listing is looked for; to a caller given the session, a session with no listing at the
 * place is not found.
 */
final class ListingMarkedForReadTest extends SessionListingsTestCase
{
    public function test_a_draft_is_refused_for_the_read_and_an_event_with_no_listing_is_not_found_to_a_reader(): void
    {
        $publisher = $this->publisher();
        $draft = $this->event('A draft', publish: false);
        [, $editor] = $this->signedIn([Permission::EventsSessionEdit]);
        [, $reader] = $this->admin();
        $before = $this->stored(SessionListing::class)->count();

        $this->markListing($draft, $publisher, [], $editor)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsSessionView->value);
        $this->markListing($draft, $publisher, [], $reader)->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertSame($before, $this->stored(SessionListing::class)->count());
    }
}
