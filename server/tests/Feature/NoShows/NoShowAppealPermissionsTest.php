<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\NoShows\NoShowAppeal;
use App\Models\Registrations\Registration;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;
use Tests\Support\FakeActorContext;

/**
 * Who may appeal a no-show, read an appeal and decline one (docs/design.md EVT-22, PRM-2, PRM-3, SEC-10,
 * SEC-32): the full set, since an appeal decides who may register again. The person and their guardian
 * appeal, a personal token of theirs too, and nobody else who holds no role: another member, the events
 * role and a key appeal nothing. Reading is the view level of events, deciding stands apart, for the board and the
 * system admin; a key reads with the view permission and declines nothing. An appeal of a person the
 * caller may not name is refused, read or declined.
 *
 * Its longer tests take seconds, so they are in the group slow, which the default run leaves out and a
 * landing runs: `mh test phpunit integration --group slow`.
 */
final class NoShowAppealPermissionsTest extends NoShowAppealsTestCase
{
    public function test_only_the_person_and_their_guardian_appeal_and_the_persons_personal_token_appeals_as_they_do(): void
    {
        [$person, $missed] = $this->missedOne();
        $refused = [];
        $refused['another member'] = $this->appeal($missed, $this->signedIn(person: $this->member(null))[1])->status();
        $refused['the events role'] = $this->appeal($missed, $this->holding(StartingRoles::EVENTS))->status();
        $refused['a reader of blocks'] = $this->appeal($missed, $this->reader())->status();
        $refused['the system admin'] = $this->appeal($missed, $this->holding(StartingRoles::SYSTEM_ADMIN))->status();
        $this->assertSame(['another member' => 403, 'the events role' => 403, 'a reader of blocks' => 403, 'the system admin' => 403], ApiTestCase::withoutTags($refused));
        $this->assertFalse($this->stored(NoShowAppeal::class)->where('event_registration_id', $missed->id)->exists());

        $this->appeal($missed, $this->signedInWithPersonalToken(person: $person)[1])->assertStatus(201);
    }

    public function test_a_key_and_the_token_of_another_link_appeal_nothing_and_read_no_step(): void
    {
        [$person, $missed] = $this->missedOne();
        [, $maker] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::ReportsReportRunExportPersonalData, Permission::EventsRegistrationBlockView, Permission::EventsNoShowAppealView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView]);
        $text = (string) $this->callOperationFromRead('POST', '/api/v1/integrationKeys', $this->keyBody([Permission::EventsRegistrationBlockView->value, Permission::EventsNoShowAppealView->value, Permission::MembersPersonView->value, Permission::MembersPersonPhotoView->value, Permission::MembersPrivatePhotoView->value, Permission::EventsEventPurchaseView->value, Permission::EventsEventRegistrationView->value, Permission::EventsEventWaitlistEntryView->value]), $maker)->assertStatus(201)->json('key');
        $asKey = ['MH-Integration-Key' => $text];
        $this->assertContains($this->appeal($missed, $asKey)->status(), [401, 403]);

        $links = $this->app->make(SinglePurposeLinks::class);
        $this->assertInstanceOf(Refusal::class, $this->actors->actingAs(FakeActorContext::job('queuedJob:registrations'), static fn (): mixed => $links->issue(SinglePurposeLinkType::ManageRegistration, $missed->public_id)), 'A registration\'s own link stops once its class has ended.');
        $upcoming = $this->registered($this->aClass(20), $person);
        DB::transaction(function () use ($upcoming): void {
            $stored = $this->stored(Registration::class)->whereKey($upcoming->id)->sole();
            $stored->fill(['reason' => 'Registered by phone.']);
            $stored->save();
        });
        $secret = $this->actors->actingAs(FakeActorContext::job('queuedJob:registrations'), static fn (): mixed => $links->issue(SinglePurposeLinkType::ManageRegistration, $upcoming->public_id));
        $this->assertIsString($secret);
        $manage = $this->exchanged($secret);
        $this->appeal($missed, $manage)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->appeal($upcoming, $manage)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$missed->public_id, headers: $manage)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertFalse($this->stored(NoShowAppeal::class)->where('event_registration_id', $missed->id)->exists());

        $this->readAppeal($this->unknownId()->value, $asKey)->assertStatus(404);
        $this->appeal($missed, $this->signedIn(person: $person)[1])->assertStatus(201);
        $appeal = $this->appealOf($missed);
        $this->readAppeal($appeal, $asKey)->assertStatus(200)->assertJsonPath('id', $appeal->public_id);
        $this->declineAppeal($appeal, $asKey)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->readAppeal($appeal, $manage)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }

    #[Group('slow')]
    public function test_reading_is_for_a_reader_of_blocks_and_declining_for_the_board_and_the_system_admin(): void
    {
        [$person, $missed] = $this->missedOne();
        $this->appeal($missed, $this->signedIn(person: $person)[1])->assertStatus(201);
        $appeal = $this->appealOf($missed);
        [$second, $other] = $this->missedOne();
        $this->appeal($other, $this->signedIn(person: $second)[1])->assertStatus(201);
        $own = $this->signedIn(person: $person)[1];

        $this->readAppeal($appeal, $own)->assertStatus(403)->assertJsonPath('error.permission', 'events.noShowAppeal.view');
        $this->declineAppeal($appeal, $own)->assertStatus(403)->assertJsonPath('error.permission', 'events.noShowAppeal.decline');
        $events = $this->holding(StartingRoles::EVENTS);
        $this->readAppeal($appeal, $events)->assertStatus(200)->assertJsonPath('status', 'pending')->assertHeader('Cache-Control', 'no-store');
        $this->declineAppeal($appeal, $events)->assertStatus(403)->assertJsonPath('error.permission', 'events.noShowAppeal.decline');
        $this->declineAppeal($appeal, $this->reader())->assertStatus(403);
        $this->assertNull($this->appealOf($missed)->declined_at);

        $board = $this->holding(StartingRoles::BOARD);
        $this->declineAppeal($appeal, $board)->assertStatus(200)->assertJsonPath('status', 'declined')->assertJsonPath('block', null);
        $this->declineAppeal($this->appealOf($other), $this->holding(StartingRoles::SYSTEM_ADMIN))->assertStatus(200)->assertJsonPath('status', 'declined');
    }

    public function test_an_appeal_of_a_person_the_caller_may_not_name_is_refused_and_who_declined_is_left_out(): void
    {
        [$person, $missed] = $this->missedOne();
        $this->appeal($missed, $this->signedIn(person: $person)[1])->assertStatus(201);
        $appeal = $this->appealOf($missed);
        [, $blind] = $this->signedIn([Permission::EventsRegistrationBlockView, Permission::EventsNoShowAppealView, Permission::EventsEventRegistrationClearNoShowExcuse, Permission::EventsEventRegistrationExcuseNoShow, Permission::EventsNoShowAppealDecline, Permission::EventsRegistrationBlockApprove, Permission::EventsRegistrationBlockDecline, Permission::EventsRegistrationBlockEnd]);

        $this->readAppeal($appeal, $blind)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->declineAppeal($appeal, $blind)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->appealOf($missed)->declined_at);
        $this->readAppeal($this->unknownId()->value, $this->reader())->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        [$admin, $deciding] = $this->signedIn([Permission::EventsEventRegistrationClearNoShowExcuse, Permission::EventsEventRegistrationExcuseNoShow, Permission::EventsNoShowAppealDecline, Permission::EventsRegistrationBlockApprove, Permission::EventsRegistrationBlockDecline, Permission::EventsRegistrationBlockEnd, Permission::EventsRegistrationBlockView, Permission::EventsNoShowAppealView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->declineAppeal($appeal, $deciding)->assertStatus(200)->assertJsonPath('declinedBy.id', $admin->public_id);
        [, $ownReader] = $this->signedIn([Permission::EventsRegistrationBlockView, Permission::EventsNoShowAppealView], person: $person);
        $read = $this->readAppeal($appeal, $ownReader)->assertStatus(200)->assertJsonMissingPath('declinedBy');
        $this->assertIsString($read->json('declinedAt'), 'The rest of the appeal is answered.');
    }

    /**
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
