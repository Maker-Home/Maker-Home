<?php

declare(strict_types=1);

namespace Tests\Feature\SessionRequests;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\SessionRequests\SendSessionRequestMessageRequest;
use App\Jobs\SessionRequests\SendSessionRequestMessageNotice;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Services\SessionRequests\ProgramSuggestionReceivers;
use App\Services\SessionRequests\SessionRequestMessageNotices;
use App\Services\SessionRequests\SessionRequestNotices;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationTarget;
use App\Support\Permissions\GrantLimit;
use App\Support\Sessions\AreaDetails;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;
use Tests\Support\MailingLists\QueuedJobWithId;

/**
 * A class suggestion's area, its stewards and its thread (docs/design.md EVT-17, EVT-46, PRM-5): a suggestion
 * names an area and is read and listed with it; a steward limited to the area lists it and closes it, and one
 * limited to another area reaches none of it; the stewards are told of it with the events role; the person who
 * suggested it and a steward write to each other, each told; a request that names no area has no thread.
 */
final class ProgramSuggestionAreaTest extends SessionRequestsTestCase
{
    /** The highest id of the queue's jobs when the test began: the jobs pushed before are other tests'. */
    private int $jobsFloor = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->jobsFloor = (int) DB::table('jobs')->max('id');
    }

    public function test_a_suggestion_names_an_area_and_is_read_and_listed_with_it(): void
    {
        $shop = $this->area('Wood shop');
        $other = $this->area('Metal shop');
        [$person, $as] = $this->signedIn();
        [, $asAdmin] = $this->sessionsAdmin();

        $made = $this->ask($person, ['suggestion' => ['name' => 'Dovetails', 'description' => 'Hand-cut joints.', 'areaId' => $shop->public_id]], $as)->assertStatus(201);
        $this->assertRespondsAsDeclared($made);
        $made->assertJsonPath('suggestion.area.id', $shop->public_id)->assertJsonPath('suggestion.area.name', $shop->name)->assertJsonPath('messageCount', 0);
        $id = (string) $made->json('id');
        $this->callOperation('GET', '/api/v1/sessionRequests?suggestion=true&status=open', headers: $asAdmin)->assertStatus(200)->assertJsonPath('items.0.suggestion.area.name', $shop->name);
        $this->ask($person, ['suggestion' => ['name' => 'Nowhere', 'description' => 'No such area.', 'areaId' => $this->unknownId()->value]], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');

        $this->callOperationFromRead('PATCH', '/api/v1/sessionRequests/'.$id, ['areaId' => $other->public_id], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('PATCH', '/api/v1/sessionRequests/'.$id, ['areaId' => $other->public_id], $asAdmin)->assertStatus(200)->assertJsonPath('suggestion.area.id', $other->public_id);
        $this->callOperationFromRead('PATCH', '/api/v1/sessionRequests/'.$id, ['areaId' => null], $asAdmin)->assertStatus(200)->assertJsonPath('suggestion.area', null);
        $this->assertNull($this->request($id)->area_id);
    }

    public function test_a_steward_of_the_area_lists_and_closes_it_and_a_steward_of_another_area_reaches_none_of_it(): void
    {
        $shop = $this->area('Wood shop');
        $bench = $this->area('Bench room', $shop);
        $other = $this->area('Metal shop');
        [$person, $as] = $this->signedIn();
        $inside = (string) $this->ask($person, ['suggestion' => ['name' => 'Dovetails', 'description' => 'Hand-cut joints.', 'areaId' => $bench->public_id]], $as)->json('id');
        $elsewhere = (string) $this->ask($person, ['suggestion' => ['name' => 'Welding', 'description' => 'MIG basics.', 'areaId' => $other->public_id]], $as)->json('id');
        $this->ask($person, ['suggestion' => ['name' => 'Anything', 'description' => 'No area.']], $as)->assertStatus(201);
        [, $asSteward] = $this->steward($shop);
        [, $asOtherSteward] = $this->steward($this->area('Paint shop'));

        $listed = (array) $this->callOperation('GET', '/api/v1/sessionRequests?suggestion=true', headers: $asSteward)->assertStatus(200)->json('items');
        $this->assertSame([$inside], array_column($listed, 'id'));
        $tagged = [...$asSteward, 'If-Match' => (string) $listed[0]['etag']];
        $this->assertSame([], (array) $this->callOperation('GET', '/api/v1/sessionRequests', headers: $asOtherSteward)->assertStatus(200)->json('items'));
        $this->callOperationFromRead('DELETE', '/api/v1/sessionRequests/'.$elsewhere.'?reason=Not+ours', headers: $asSteward)->assertStatus(403);
        $this->callOperationFromRead('DELETE', '/api/v1/sessionRequests/'.$inside.'?reason=Not+ours', headers: $asOtherSteward)->assertStatus(403);
        $this->callOperation('PATCH', '/api/v1/sessionRequests/'.$inside, ['areaId' => $other->public_id], $tagged)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('DELETE', '/api/v1/sessionRequests/'.$inside.'?reason='.rawurlencode('We have no room for it.'), headers: $tagged)->assertStatus(200)->assertJsonPath('status', 'closed');

        $this->assertSame(1, $this->sendNotices());
        $this->assertSame([['program' => 'Dovetails', 'reason' => 'We have no room for it.']], self::withoutTags($this->noticesTo(SessionRequestNotices::CLOSED, $person)));
    }

    public function test_the_stewards_of_the_area_are_told_of_a_suggestion_with_the_events_role(): void
    {
        $shop = $this->area('Wood shop');
        [$person, $as] = $this->signedIn();
        [$steward] = $this->steward($shop);
        [$otherSteward] = $this->steward($this->area('Paint shop'));
        $id = (string) $this->ask($person, ['suggestion' => ['name' => 'Dovetails', 'description' => 'Hand-cut joints.', 'areaId' => $shop->public_id]], $as)->json('id');
        $hook = $this->hooksAbout(HookName::SessionRequestCreated, $id)[0];
        $this->assertSame($shop->public_id, $hook['areaId']);

        $entry = $this->app->make(NotificationCatalogue::class)->find(SessionRequestNotices::SUGGESTED);
        $this->assertNotNull($entry);
        $announced = new HookAnnouncement($this->unknownId(), HookName::SessionRequestCreated, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['sessionRequestId' => $id, 'personId' => $person->public_id], [], [], $person->public_id, null, null);
        $targets = $this->app->make(ProgramSuggestionReceivers::class)->getTargets($entry, $announced);
        $told = array_values(array_filter($targets, static fn (NotificationTarget $target): bool => $target->recipient->person?->id === $steward->id));

        $this->assertCount(1, $told);
        $this->assertSame(' for '.$shop->name, $told[0]->parameters[ProgramSuggestionReceivers::AREA]);
        $this->assertSame($person->display_name, $told[0]->parameters['person']);
        $this->assertSame([], array_filter($targets, static fn (NotificationTarget $target): bool => in_array($target->recipient->person?->id, [$otherSteward->id, $person->id], true)));
    }

    public function test_the_person_and_a_steward_write_to_each_other_and_each_is_told(): void
    {
        $shop = $this->area('Wood shop');
        [$person, $as] = $this->signedIn();
        [$steward, $asSteward] = $this->steward($shop);
        [, $asOtherSteward] = $this->steward($this->area('Paint shop'));
        $id = (string) $this->ask($person, ['suggestion' => ['name' => 'Dovetails', 'description' => 'Hand-cut joints.', 'areaId' => $shop->public_id]], $as)->json('id');

        $asked = $this->write($id, 'Could it use the bench room?', $as)->assertStatus(201);
        $this->assertRespondsAsDeclared($asked);
        $asked->assertJsonPath('writtenAs', 'member')->assertJsonPath('writtenBy.id', $person->public_id);
        $this->assertSame(1, $this->sendMessageNotices());
        $this->assertSame('Could it use the bench room?', $this->noticesTo(SessionRequestMessageNotices::FROM_MEMBER, $steward)[0]['message']);
        $listed = $this->callOperation('GET', '/api/v1/sessionRequests/'.$id.'/messages', headers: $asSteward)->assertStatus(200);
        $this->assertRespondsAsDeclared($listed);
        $listed->assertJsonPath('items.0.text', 'Could it use the bench room?');
        $this->callOperation('GET', '/api/v1/sessionRequests/'.$id.'/messages', headers: $asOtherSteward)->assertStatus(403);

        $this->write($id, 'Yes, on Saturdays.', $asSteward)->assertStatus(201)->assertJsonPath('writtenAs', 'steward');
        $this->assertSame(1, $this->sendMessageNotices());
        $this->assertSame('Yes, on Saturdays.', $this->noticesTo(SessionRequestMessageNotices::FROM_STEWARD, $person)[0]['message']);
        $this->assertSame([], $this->noticesTo(SessionRequestMessageNotices::FROM_MEMBER, $person));
        $this->assertSame(['Yes, on Saturdays.', 'Could it use the bench room?'], array_column((array) $this->callOperation('GET', '/api/v1/sessionRequests/'.$id.'/messages', headers: $as)->assertStatus(200)->json('items'), 'text'));
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/sessionRequests', headers: $as)->assertJsonPath('items.0.messageCount', 2);
    }

    public function test_a_suggestion_whose_area_has_no_steward_takes_no_message_from_its_person_until_one_is_given(): void
    {
        $shop = $this->area('Wood shop');
        [$person, $as] = $this->signedIn();
        $made = $this->ask($person, ['suggestion' => ['name' => 'Dovetails', 'description' => 'Hand-cut joints.', 'areaId' => $shop->public_id]], $as)->assertStatus(201)->assertJsonPath('mayMessage', false);
        $id = (string) $made->json('id');

        $this->write($id, 'Anyone there?', $as)->assertJsonPath('error.code', 'messagingClosed')->assertJsonPath('error.message', 'This area has no steward yet.');
        $this->steward($shop);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/sessionRequests', headers: $as)->assertJsonPath('items.0.mayMessage', true);
        $this->write($id, 'Anyone there?', $as)->assertStatus(201);
    }

    public function test_a_request_that_names_no_area_has_no_thread(): void
    {
        [$person, $as] = $this->signedIn();
        $id = (string) $this->ask($person, ['suggestion' => ['name' => 'Anything', 'description' => 'No area.']], $as)->json('id');

        $this->write($id, 'Hello?', $as)->assertJsonPath('error.code', 'messagingClosed');
        $this->assertSame([], (array) $this->callOperation('GET', '/api/v1/sessionRequests/'.$id.'/messages', headers: $as)->assertStatus(200)->json('items'));
    }

    /**
     * An area made through the areas part's fixture, inside another where one is given.
     *
     * @param  string  $stem  The start of its name.
     * @param  ?Area  $inside  The area it goes inside; null for one at the top.
     */
    private function area(string $stem, ?Area $inside = null): Area
    {
        $fixture = $this->app->make(AreaFixture::class);
        $facts = $fixture->area($stem, $inside === null ? null : new AreaDetails($inside->id, $inside->public_id, $inside->name, false, null));

        return $this->stored(Area::class)->where('public_id', $facts->id)->sole();
    }

    /**
     * A steward of an area: a person signed in who holds the session requests' view, edit and delete limited to it.
     *
     * @param  Area  $area  The area.
     * @return array{0: Person, 1: array<string, string>}
     */
    private function steward(Area $area): array
    {
        [$steward, $headers] = $this->signedIn([Permission::MembersPersonView]);
        $this->grantPermissions($steward, [Permission::EventsSessionRequestView, Permission::EventsSessionRequestEdit, Permission::EventsSessionRequestDelete], new GrantLimit(HoldingLimitType::Area, $area->public_id));

        return [$steward, $headers];
    }

    /**
     * Write a message in a suggestion's thread, with a key of its own.
     *
     * @param  string  $id  The suggestion's public id.
     * @param  string  $text  What to say.
     * @param  array<string, string>  $as  Who writes.
     * @return TestResponse<Response>
     */
    private function write(string $id, string $text, array $as): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/sessionRequests/'.$id.'/messages', ['text' => $text], [...$as, 'Idempotency-Key' => 'message-'.$this->unknownId()->value]);
        $this->app->forgetInstance(SendSessionRequestMessageRequest::class);

        return $response;
    }

    /**
     * Run each notice of a suggestion's messages this test pushed, as a worker would, and take it off the queue.
     *
     * @return int How many were run.
     */
    private function sendMessageNotices(): int
    {
        $run = 0;
        foreach (DB::table('jobs')->where('id', '>', $this->jobsFloor)->where('payload', 'like', '%SendSessionRequestMessageNotice%')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendSessionRequestMessageNotice::class]]) : null;
            DB::table('jobs')->where('id', $row->id)->delete();
            if (! $job instanceof SendSessionRequestMessageNotice) {
                continue;
            }
            $job->setJob(new QueuedJobWithId('job-'.$this->unknownId()->value));
            $this->actors->actingAs(FakeActorContext::job('queuedJob:sendSessionRequestMessageNotice'), function () use ($job): bool {
                $this->app->call([$job, 'handle']);

                return true;
            });
            $run++;
        }

        return $run;
    }
}
