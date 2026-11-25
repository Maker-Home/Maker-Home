<?php

declare(strict_types=1);

namespace Tests\Feature\EventListings;

use App\Enums\Catalogue\Permission;
use App\Models\EventListings\EventListing;

/**
 * Marking a listing posted by hand (docs/design.md SEC-10, EVT-38): the caller is judged first, so a draft
 * event, to a caller who may edit events but not read every one, is refused for the permission to view
 * events before its listing is looked for; to a caller given the event, an event with no listing at the
 * place is not found.
 */
final class ListingMarkedForReadTest extends EventListingsTestCase
{
    public function test_a_draft_is_refused_for_the_read_and_an_event_with_no_listing_is_not_found_to_a_reader(): void
    {
        $publisher = $this->publisher();
        $draft = $this->event('A draft', publish: false);
        [, $editor] = $this->signedIn([Permission::EventsEventEdit]);
        [, $reader] = $this->admin();
        $before = $this->stored(EventListing::class)->count();

        $this->markListing($draft, $publisher, [], $editor)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsEventView->value);
        $this->markListing($draft, $publisher, [], $reader)->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertSame($before, $this->stored(EventListing::class)->count());
    }
}
