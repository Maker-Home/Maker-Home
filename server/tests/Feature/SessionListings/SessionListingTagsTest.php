<?php

declare(strict_types=1);

namespace Tests\Feature\SessionListings;

use App\Enums\Catalogue\HookName;
use App\Models\SessionListings\SessionPublisherDefault;
use App\Services\SessionListings\SessionListingDestinations;
use App\Services\SessionListings\SessionPublisherDefaultRepository;
use App\Services\Sessions\SessionRepository;
use App\Support\Refusal;
use App\Support\Sessions\SessionInput;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\GuardedWrites;

/**
 * The writes of session listings take the tag of the record they were drawn from (docs/design.md API-26, EVT-38):
 * marking a listing posted takes its session's, of which a listing is a part, and setting a destination's defaults takes
 * the destination's row in the list of destinations. Each is refused from a tag a change meanwhile moved past, with nothing
 * written and no audit entry, and taken from the current one, answering its record with the tag a client now
 * finds.
 */
final class SessionListingTagsTest extends SessionListingsTestCase
{
    use GuardedWrites;

    public function test_each_write_is_refused_from_a_stale_tag_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->admin();
        $writes = [
            'markSessionListingPosted' => function (): array {
                $publisher = $this->publisher();
                $this->script->misbehave($publisher->name(), 'post', 'refuse');
                $session = $this->event();
                $this->announce(HookName::SessionPublished, $session);
                $this->work([$session]);
                $listing = $this->listing($session, $publisher);

                return [
                    'method' => 'POST',
                    'uri' => '/api/v1/sessions/'.$session->public_id.'/listings/'.$publisher->id->value.'/markPosted',
                    'body' => [],
                    'meanwhile' => function () use ($session): void {
                        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SessionRepository::class)->change($session, new SessionInput(sent: ['note'], note: 'Changed meanwhile '.bin2hex(random_bytes(3)))));
                    },
                    'stored' => fn (): array => [(array) DB::table('session_listings')->where('id', $listing->id)->first(), (array) DB::table('sessions')->where('id', $session->id)->first()],
                ];
            },
            'setSessionPublisherDefaults' => function (): array {
                $publisher = $this->publisher();
                $destination = $this->app->make(SessionListingDestinations::class)->ofRecord((int) $publisher->recordId);
                $this->assertNotNull($destination);

                return [
                    'method' => 'PUT',
                    'uri' => '/api/v1/sessionPublishers/'.$publisher->id->value.'/defaults',
                    'body' => ['class' => true, 'event' => false],
                    'meanwhile' => function () use ($destination): void {
                        $this->app->make(SessionPublisherDefaultRepository::class)->set($destination, ['class' => false, 'event' => true]);
                    },
                    'stored' => fn (): array => $this->stored(SessionPublisherDefault::class)->where('plugin_id', $publisher->recordId)->orderBy('id')->get()->map(static fn (SessionPublisherDefault $row): array => $row->getAttributes())->all(),
                ];
            },
        ];

        $this->assertStaleRefusedAndCurrentTakenAsSent($writes, $as);
    }
}
