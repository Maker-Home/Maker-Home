<?php

declare(strict_types=1);

namespace Tests\Feature\EventListings;

use App\Enums\Catalogue\HookName;
use App\Models\EventListings\EventPublisherDefault;
use App\Services\EventListings\EventListingDestinations;
use App\Services\EventListings\EventPublisherDefaultRepository;
use App\Services\Events\EventRepository;
use App\Support\Events\EventInput;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\GuardedWrites;

/**
 * The writes of event listings take the tag of the record they were drawn from (docs/design.md API-26, EVT-38):
 * marking a listing posted takes its event's, of which a listing is a part, and setting a destination's defaults takes
 * the destination's row in the list of destinations. Each is refused from a tag a change meanwhile moved past, with nothing
 * written and no audit entry, and taken from the current one, answering its record with the tag a client now
 * finds.
 */
final class EventListingTagsTest extends EventListingsTestCase
{
    use GuardedWrites;

    public function test_each_write_is_refused_from_a_stale_tag_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->admin();
        $writes = [
            'markEventListingPosted' => function (): array {
                $publisher = $this->publisher();
                $this->script->misbehave($publisher->name(), 'post', 'refuse');
                $event = $this->event();
                $this->announce(HookName::EventPublished, $event);
                $this->work([$event]);
                $listing = $this->listing($event, $publisher);

                return [
                    'method' => 'POST',
                    'uri' => '/api/v1/events/'.$event->public_id.'/listings/'.$publisher->id->value.'/markPosted',
                    'body' => [],
                    'meanwhile' => function () use ($event): void {
                        $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventRepository::class)->change($event, new EventInput(sent: ['title'], title: 'Intro to soldering, moved '.bin2hex(random_bytes(3)))));
                    },
                    'stored' => fn (): array => [(array) DB::table('event_listings')->where('id', $listing->id)->first(), (array) DB::table('events')->where('id', $event->id)->first()],
                ];
            },
            'setEventPublisherDefaults' => function (): array {
                $publisher = $this->publisher();
                $destination = $this->app->make(EventListingDestinations::class)->ofRecord((int) $publisher->recordId);
                $this->assertNotNull($destination);

                return [
                    'method' => 'PUT',
                    'uri' => '/api/v1/eventPublishers/'.$publisher->id->value.'/defaults',
                    'body' => ['class' => true, 'generalEvent' => false],
                    'meanwhile' => function () use ($destination): void {
                        $this->app->make(EventPublisherDefaultRepository::class)->set($destination, ['class' => false, 'generalEvent' => true]);
                    },
                    'stored' => fn (): array => $this->stored(EventPublisherDefault::class)->where('plugin_id', $publisher->recordId)->orderBy('id')->get()->map(static fn (EventPublisherDefault $row): array => $row->getAttributes())->all(),
                ];
            },
        ];

        $this->assertStaleRefusedAndCurrentTakenAsSent($writes, $as);
    }
}
