<?php

declare(strict_types=1);

namespace Tests\Feature\DirectorySyncs;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Jobs\DirectorySyncs\SendDirectorySyncNotice;
use App\Models\DirectorySyncs\DirectorySync;
use App\Models\Programs\Program;
use App\Services\Programs\Programs;
use App\Support\DirectorySyncs\DirectorySyncNotices;
use Database\Fixtures\SessionFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Integrations\FakeMessageTransportPlugin;
use Tests\Support\Sessions\SetUpForSessions;

/**
 * Changing a directory sync, and stepping through the list of them (docs/design.md SLK-4, ADM-1, API-4,
 * SEC-59): the set of people a directory sync follows is the one thing of it that changes, under a version tag,
 * a recent reauthentication and the permission to edit directory syncs; the answer is the record as read, whether
 * it removes people worked out for the new set; and the next run adds the new set's people and removes and tells
 * those in the channel who are not in it, unless the new set only grows. A directory sync's page steps through
 * the list by the channel's name.
 */
final class DirectorySyncChangeTest extends DirectorySyncsTestCase
{
    public function test_the_change_answers_the_record_with_the_new_set_and_whether_it_removes_people(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDirectorySyncView, Permission::MessagesDirectorySyncEdit]);
        $this->askTheDoubleForAuthorization();
        $chat = $this->keeper();
        $channel = $this->synced($chat, $this->channelId(), $this->role());
        $program = $this->program();
        $before = $this->callOperation('GET', '/api/v1/directorySyncs/'.$channel->public_id, headers: $as)->assertStatus(200)->assertJsonPath('removesPeople', true);

        $changed = $this->changed($channel, ['peopleSet' => ['set' => 'completedProgram', 'recordId' => $program->public_id]], $as)->assertStatus(200)
            ->assertJsonPath('id', $channel->public_id)
            ->assertJsonPath('peopleSet', ['set' => 'completedProgram', 'record' => ['id' => $program->public_id, 'name' => $program->name]])
            ->assertJsonPath('removesPeople', false)
            ->assertJsonPath('channelId', $channel->channel_reference)
            ->assertJsonPath('channelName', $channel->channel_name);

        $this->assertNotSame($before->json('etag'), $changed->json('etag'));
        $this->assertSame('no-store', $changed->headers->get('Cache-Control'));
        $this->assertSame(['completedProgram', $program->public_id], [$channel->refresh()->people_set->value, $channel->people_set_record]);
        $this->assertSame($changed->json(), $this->callOperation('GET', '/api/v1/directorySyncs/'.$channel->public_id, headers: $as)->json(), 'The answer is the record as read.');
    }

    public function test_a_change_needs_the_tag_it_was_read_with(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDirectorySyncView, Permission::MessagesDirectorySyncEdit]);
        $this->askTheDoubleForAuthorization();
        $channel = $this->synced($this->keeper(), $this->channelId(), $this->role());
        $read = (string) $this->callOperation('GET', '/api/v1/directorySyncs/'.$channel->public_id, headers: $as)->json('etag');

        $this->callOperation('PATCH', '/api/v1/directorySyncs/'.$channel->public_id, ['peopleSet' => ['set' => 'instructors']], $as)->assertStatus(428)->assertJsonPath('error.code', 'ifMatchNeeded');
        $this->changed($channel, ['peopleSet' => ['set' => 'goodStanding']], $as)->assertStatus(200);
        $this->callOperation('PATCH', '/api/v1/directorySyncs/'.$channel->public_id, ['peopleSet' => ['set' => 'instructors']], [...$as, 'If-Match' => $read])->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');

        $this->assertSame('goodStanding', $channel->refresh()->people_set->value);
    }

    public function test_a_change_asks_the_permission_a_recent_reauthentication_and_a_full_token(): void
    {
        [, $viewer] = $this->signedIn([Permission::MessagesDirectorySyncView, Permission::MessagesDirectorySyncCreate, Permission::MessagesDirectorySyncDelete]);
        [, $narrowed] = $this->signedIn([Permission::MessagesDirectorySyncView, Permission::MessagesDirectorySyncEdit], TokenScope::MessagesRead);
        [, $as] = $this->signedIn([Permission::MessagesDirectorySyncView, Permission::MessagesDirectorySyncEdit]);
        $this->askTheDoubleForAuthorization();
        $channel = $this->synced($this->keeper(), $this->channelId(), $this->role());
        $body = ['peopleSet' => ['set' => 'instructors']];

        $this->changed($channel, $body, $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'messages.directorySync.edit');
        $this->callOperation('PATCH', '/api/v1/directorySyncs/'.$channel->public_id, $body, [...$narrowed, 'If-Match' => 'W/"any"'])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->reauthentications->given = false;
        $this->changed($channel, $body, $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertSame('roleHolders', $channel->refresh()->people_set->value);
    }

    public function test_a_set_that_cannot_be_chosen_and_the_channel_s_own_facts_are_refused_and_nothing_changes(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDirectorySyncView, Permission::MessagesDirectorySyncEdit]);
        $this->askTheDoubleForAuthorization();
        $role = $this->role();
        $channel = $this->synced($this->keeper(), $this->channelId(), $role);

        $this->changed($channel, ['peopleSet' => ['set' => 'roleHolders', 'recordId' => $this->unknownId()->value]], $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['peopleSet']]]);
        $this->changed($channel, ['peopleSet' => ['set' => 'instructors'], 'channelName' => 'renamed'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['channelName']]]);

        $channel->refresh();
        $this->assertSame(['roleHolders', $role->public_id], [$channel->people_set->value, $channel->people_set_record]);
    }

    public function test_a_directory_sync_s_neighbors_step_the_list_by_the_channel_s_name(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDirectorySyncView]);
        $this->askTheDoubleForAuthorization();
        $chat = $this->keeper();
        $role = $this->role();
        $syncs = [];
        foreach ([1, 2, 3] as $ignored) {
            $sync = $this->synced($chat, $this->channelId(), $role);
            $syncs[$sync->channel_name] = $sync->public_id;
        }
        ksort($syncs, SORT_STRING);
        [$first, $middle, $last] = array_values($syncs);

        $placed = $this->callOperation('GET', '/api/v1/directorySyncs/'.$middle.'/neighbors?set=roleHolders&recordId='.$role->public_id, headers: $as)->assertStatus(200);

        $this->assertSame([$first, $last, 2, 3, true], [$placed->json('previous.id'), $placed->json('next.id'), $placed->json('place'), $placed->json('totalSize'), $placed->json('inList')]);
        $this->assertSame(array_search($first, $syncs, true), $placed->json('previous.name'), 'A neighbor is named by its channel.');
    }

    public function test_after_a_change_the_next_run_follows_the_new_set_and_a_set_that_only_grows_removes_nobody(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDirectorySyncView, Permission::MessagesDirectorySyncEdit]);
        $this->askTheDoubleForAuthorization();
        $this->transport();
        $chat = $this->keeper();
        $old = $this->role();
        $new = $this->role();
        $leaving = $this->knownPerson();
        $joining = $this->people->person();
        $this->grantRoleTo($leaving, $old);
        $this->grantRoleTo($joining, $new);
        $leavingAccount = $this->tieChat($leaving, $chat);
        $joiningAccount = $this->tieChat($joining, $chat);
        $channelId = $this->channelId([FakeMessageTransportPlugin::OWN_ACCOUNT, $leavingAccount]);
        $channel = $this->synced($chat, $channelId, $old);
        $this->syncOnce($channel);

        $this->changed($channel, ['peopleSet' => ['set' => 'roleHolders', 'recordId' => $new->public_id]], $as)->assertStatus(200);
        $this->syncOnce($channel);

        $this->assertSame(self::sorted([FakeMessageTransportPlugin::OWN_ACCOUNT, $joiningAccount]), $this->membersOf($channelId), 'The new set\'s people are added and the old set\'s removed.');
        $this->assertSame([DirectorySyncNotices::REMOVED], array_map(static fn (SendDirectorySyncNotice $job): string => $job->key, $this->workNotices()));
        $this->assertCount(1, $this->outbox->to($this->emailOf($leaving)), 'The person removed is told.');

        $this->changed($channel, ['peopleSet' => ['set' => 'completedProgram', 'recordId' => $this->program()->public_id]], $as)->assertStatus(200);
        $this->syncOnce($channel);

        $this->assertSame(self::sorted([FakeMessageTransportPlugin::OWN_ACCOUNT, $joiningAccount]), $this->membersOf($channelId), 'A set that only grows removes nobody.');
        $this->assertSame(1, $this->kept->removals);
    }

    /**
     * Change a directory sync as a client that read it first.
     *
     * @param  DirectorySync  $channel  The directory sync.
     * @param  array<string, mixed>  $body  What is sent.
     * @param  array<string, string>  $as  Who calls.
     * @return TestResponse<Response>
     */
    private function changed(DirectorySync $channel, array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('PATCH', '/api/v1/directorySyncs/'.$channel->public_id, $body, $as);
    }

    /**
     * A program in use that nobody has completed.
     */
    private function program(): Program
    {
        $free = $this->app->make(SessionFixture::class)->money(0);
        $details = $this->app->make(SetUpForSessions::class)->twoPriceProgram($free, $free, $free);
        $program = $this->app->make(Programs::class)->record($details->id);
        $this->assertInstanceOf(Program::class, $program);

        return $program;
    }

    /**
     * Accounts in the order {@see membersOf()} gives them.
     *
     * @param  list<string>  $accounts  The accounts.
     * @return list<string>
     */
    private static function sorted(array $accounts): array
    {
        sort($accounts);

        return $accounts;
    }
}
