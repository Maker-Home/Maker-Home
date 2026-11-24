<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Models\Registrations\Registration;
use App\Support\Api\Caller;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;

/**
 * Who may read, block and unblock (docs/design.md EVT-21, PRM-2, PRM-3, SEC-10): the critical test set.
 * Each operation is refused, naming its permission, to a caller without it. Reading is the view level of
 * events, so the events role reads and decides nothing; deciding stands apart from the levels, given to
 * the board's role, and to the system admin through every permission; it is for a person only, so a key
 * reads and decides nothing, and a decision names who made it. A block is its person's record: one whose
 * person the caller may not name is answered not found, decided or ended by nobody, and is on no page of
 * the list; who decided and ended it are left out for a caller who may not name that admin.
 */
final class RegistrationBlockPermissionsTest extends RegistrationBlocksTestCase
{
    public function test_each_operation_is_refused_naming_its_permission_to_a_caller_without_it(): void
    {
        [, $block, $missed] = $this->waitingBlock();
        [, $member] = $this->signedIn(person: $this->member(null));
        $calls = [
            'events.registrationBlock.view' => [
                fn (array $as): TestResponse => $this->callOperation('GET', '/api/v1/registrationBlocks', headers: $as),
                fn (array $as): TestResponse => $this->read($block, $as),
            ],
            'events.registrationBlock.decide' => [
                fn (array $as): TestResponse => $this->approve($block, $as),
                fn (array $as): TestResponse => $this->decline($block, $as),
                fn (array $as): TestResponse => $this->end($block, $as),
                fn (array $as): TestResponse => $this->excuseThrough($missed[1], $as),
                fn (array $as): TestResponse => $this->clearThrough($missed[1], $as),
            ],
        ];

        foreach ($calls as $permission => $each) {
            foreach ($each as $call) {
                $call($member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $permission);
                if ($permission === 'events.registrationBlock.decide') {
                    $call($this->reader())->assertStatus(403)->assertJsonPath('error.permission', $permission);
                }
            }
        }
        $this->assertSame('pending', $this->fresh($block)->state->value);
        $this->assertNull($this->stored(Registration::class)->whereKey($missed[1]->id)->sole()->no_show_excused_at);
    }

    public function test_the_events_role_reads_and_decides_nothing_and_the_board_and_a_system_admin_decide(): void
    {
        [, $first] = $this->waitingBlock();
        [, $second] = $this->waitingBlock();
        $events = $this->holding(StartingRoles::EVENTS);
        $this->assertTrue(Permission::EventsRegistrationBlockView->level()?->value === 'view');
        $this->assertNull(Permission::EventsRegistrationBlockDecide->level(), 'Deciding stands apart from the levels.');

        $this->read($first, $events)->assertStatus(200)->assertJsonPath('status', 'pending');
        $this->assertContains($first->public_id, $this->listed('status=pending', $events));
        $this->approve($first, $events)->assertStatus(403)->assertJsonPath('error.permission', 'events.registrationBlock.decide');
        $this->decline($first, $events)->assertStatus(403);
        $this->assertSame('pending', $this->fresh($first)->state->value);

        $this->approve($first, $this->holding(StartingRoles::BOARD))->assertStatus(200)->assertJsonPath('status', 'active');
        $this->decline($second, $this->holding(StartingRoles::SYSTEM_ADMIN))->assertStatus(200)->assertJsonPath('status', 'declined');
        foreach (['Treasurer', StartingRoles::MEMBERSHIP, 'Communications', 'Employee'] as $name) {
            $this->end($first, $this->holding($name))->assertStatus(403);
        }
        $this->assertSame('active', $this->read($first, $events)->json('status'));
    }

    public function test_deciding_is_for_a_person_so_a_key_decides_nothing_and_reads_with_the_view_permission(): void
    {
        [, $block] = $this->waitingBlock();
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId());
        $this->assertInstanceOf(Refusal::class, $this->app->make(PermissionAnswer::class)->forOperation($key, Permission::EventsRegistrationBlockDecide));

        [, $maker] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::ReportsReportRunExportPersonalData, Permission::EventsRegistrationBlockView, Permission::EventsNoShowAppealView, Permission::EventsEventRegistrationClearNoShowExcuse, Permission::EventsEventRegistrationExcuseNoShow, Permission::EventsNoShowAppealDecline, Permission::EventsRegistrationBlockApprove, Permission::EventsRegistrationBlockDecline, Permission::EventsRegistrationBlockEnd, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $refused = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', $this->keyBody([Permission::EventsEventRegistrationClearNoShowExcuse, Permission::EventsEventRegistrationExcuseNoShow, Permission::EventsNoShowAppealDecline, Permission::EventsRegistrationBlockApprove, Permission::EventsRegistrationBlockDecline, Permission::EventsRegistrationBlockEnd->value]), $maker);
        $made = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', $this->keyBody([Permission::EventsRegistrationBlockView, Permission::EventsNoShowAppealView->value, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView->value]), $maker);
        $text = (string) $made->assertStatus(201)->json('key');
        $asKey = ['MH-Integration-Key' => $text];

        $this->read($block, $asKey)->assertStatus(200)->assertJsonPath('id', $block->public_id);
        $this->approve($block, $asKey)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame('pending', $this->fresh($block)->state->value);

        [$admin, $as] = $this->signedIn([Permission::EventsEventRegistrationClearNoShowExcuse, Permission::EventsEventRegistrationExcuseNoShow, Permission::EventsNoShowAppealDecline, Permission::EventsRegistrationBlockApprove, Permission::EventsRegistrationBlockDecline, Permission::EventsRegistrationBlockEnd, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->approve($block, $as)->assertStatus(200)->assertJsonPath('decidedBy.id', $admin->public_id);
        $this->assertSame($admin->id, $this->fresh($block)->decided_by_person_id);
    }

    public function test_a_block_of_a_person_the_caller_may_not_name_is_not_found_and_on_no_page(): void
    {
        [$person, $block, $missed] = $this->waitingBlock();
        $this->waitingBlock();
        [, $blind] = $this->signedIn([Permission::EventsRegistrationBlockView, Permission::EventsNoShowAppealView, Permission::EventsEventRegistrationClearNoShowExcuse, Permission::EventsEventRegistrationExcuseNoShow, Permission::EventsNoShowAppealDecline, Permission::EventsRegistrationBlockApprove, Permission::EventsRegistrationBlockDecline, Permission::EventsRegistrationBlockEnd]);
        $before = $this->fresh($block)->updated_at;

        $this->read($block, $blind)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->approve($block, $blind)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->excuseThrough($missed[1], $blind)->assertStatus(404);
        $this->read($this->unknownId()->value, $this->reader())->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertNotContains($block->public_id, $this->listed('', $blind));
        $this->assertSame([], $this->listed('personId='.$person->public_id, $blind));
        $page = $this->callOperation('GET', '/api/v1/registrationBlocks?limit=1', headers: $blind)->assertStatus(200);
        $this->assertSame([[], null], [$page->json('items'), $page->json('nextCursor')], 'Left out before the page is cut, so no page tells of them.');
        $this->assertEquals($before, $this->fresh($block)->updated_at);
        $this->assertSame('pending', $this->fresh($block)->state->value);
        $this->decline($block, $blind)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->approve($block, $this->decider())->assertStatus(200);
        $this->end($block, $blind)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame([null, null], [$this->fresh($block)->decline_reason, $this->fresh($block)->ended_by_person_id]);

        $seen = $this->read($block, $this->reader())->assertStatus(200)->assertJsonPath('person.id', $person->public_id);
        $this->assertStringContainsString('no-store', (string) $seen->headers->get('Cache-Control'));
        $this->assertSame([$block->public_id], $this->listed('personId='.$person->public_id, $this->reader()));
    }

    public function test_who_decided_and_who_ended_a_block_are_left_out_for_a_caller_who_may_not_see_that_admin(): void
    {
        [$person, $block] = $this->waitingBlock();
        $this->approve($block, $this->decider())->assertStatus(200);
        $this->end($block, $this->decider())->assertStatus(200);
        [, $ownReader] = $this->signedIn([Permission::EventsRegistrationBlockView, Permission::EventsNoShowAppealView], person: $person);

        $read = $this->read($block, $ownReader)->assertStatus(200)->assertJsonPath('status', 'ended')->assertJsonPath('person.id', $person->public_id);

        $read->assertJsonMissingPath('decidedBy')->assertJsonMissingPath('endedBy');
        $this->assertIsString($read->json('decidedAt'), 'The rest of the block is answered.');
        $this->assertIsString($this->read($block, $this->reader())->json('decidedBy.id'), 'A caller who sees every person is told who.');
    }

    /**
     * The body of making an integration key.    /**
     * The body of making an integration key.
     *
     * @param  list<string>  $permissions  What it is given.
     * @return array<string, mixed>
     */
    private function keyBody(array $permissions): array
    {
        return [
            'name' => 'Key '.$this->unknownId()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => $permissions,
        ];
    }
}
