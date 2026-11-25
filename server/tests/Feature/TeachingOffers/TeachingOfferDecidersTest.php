<?php

declare(strict_types=1);

namespace Tests\Feature\TeachingOffers;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use Carbon\CarbonImmutable;

/**
 * Who may accept, decline and withdraw an offer to teach (docs/design.md EVT-18, API-10, P12, PRM-14):
 * accepting is decided by a person who holds `events.teachingOffer.accept`, declining by one who holds
 * `events.teachingOffer.decline`, and accepting also asks `events.event.create`; withdrawing is the instructor's own act on their own offer alone. Each
 * operation is called by a role with and without the permission, by the instructor for their own offer and
 * another's, by a key that holds everything a key may, and by a personal token. Nobody refused ends the offer
 * or announces anything.
 */
final class TeachingOfferDecidersTest extends TeachingOffersTestCase
{
    public function test_accepting_is_for_a_person_who_decides_offers_and_manages_events(): void
    {
        [$id, $teacher, $as, $other] = $this->twoOffers();
        [$admin, $asAdmin] = $this->eventsAdmin();
        [, $asEditor] = $this->signedIn([Permission::EventsClassRequestDelete, Permission::EventsClassRequestEdit, Permission::EventsTeachingOfferView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $body = ['startsAt' => $this->starts()[0]];

        $this->accept($id, $body, $asEditor)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->accept($id, $body, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->accept($other, $body, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->accept($id, $body, $this->key())->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertOpen($id, HookName::TeachingOfferAccepted);

        $this->accept($id, $body, $asAdmin)->assertStatus(200)->assertJsonPath('status', 'accepted');
        $this->assertSame($admin->id, $this->offerRecord($id)->ended_by_person_id, 'A decided offer names who decided it.');
        $this->assertSame($teacher->id, $this->offerRecord($id)->person_id);
    }

    public function test_declining_is_for_a_person_who_decides_offers(): void
    {
        [$id, , $as, $other] = $this->twoOffers();
        [$admin, $asAdmin] = $this->eventsAdmin();
        [, $asEditor] = $this->signedIn([Permission::EventsClassRequestDelete, Permission::EventsClassRequestEdit, Permission::EventsTeachingOfferView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $body = ['reason' => 'Another instructor is teaching it.'];

        $this->decline($id, $body, $asEditor)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->decline($id, $body, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->decline($other, $body, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->decline($id, $body, $this->key())->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertOpen($id, HookName::TeachingOfferDeclined);

        $this->decline($id, $body, $asAdmin)->assertStatus(200)->assertJsonPath('status', 'declined')->assertHeader('Cache-Control', 'no-store');
        $this->assertSame($admin->id, $this->offerRecord($id)->ended_by_person_id);
        $this->assertCount(1, $this->hooksWith(HookName::TeachingOfferDeclined, 'teachingOfferId', $id));
    }

    public function test_withdrawing_is_the_instructor_s_own_act_on_their_own_offer_alone(): void
    {
        [$id, $teacher, $as, $other] = $this->twoOffers();
        [, $asAdmin] = $this->eventsAdmin();
        [, $asGlobal] = $this->signedIn([Permission::SystemGlobalAdmin]);

        $this->withdraw($other, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->withdraw($id, $asAdmin)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->withdraw($id, $asGlobal)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->withdraw($id, $this->key())->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertOpen($id, HookName::TeachingOfferWithdrawn);
        $this->assertNull($this->offerRecord($other)->ended_as);

        $this->withdraw($id, $as)->assertStatus(200)->assertJsonPath('status', 'withdrawn');
        $this->assertSame($teacher->id, $this->offerRecord($id)->ended_by_person_id);
    }

    /**
     * An instructor's open offer for a course and another instructor's for the same course.
     *
     * @return array{0: string, 1: Person, 2: array<string, string>, 3: string} The first offer's id, its
     *                                                                          instructor, their header, and the
     *                                                                          other offer's id.
     */
    private function twoOffers(): array
    {
        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        [$otherTeacher, $asOther] = $this->teacherOf($course);
        $id = (string) $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $this->starts()], $as)->assertStatus(201)->json('id');
        $other = (string) $this->offer($otherTeacher, ['courseId' => $course->public_id, 'starts' => $this->starts()], $asOther)->assertStatus(201)->json('id');

        return [$id, $teacher, $as, $other];
    }

    /**
     * The header of a key that holds every permission of the part a key may hold, and what making a class
     * and reading people ask.
     *
     * @return array<string, string>
     */
    private function key(): array
    {
        $permissions = [Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsTeachingOfferView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::ReportsReportRunExportPersonalData, ...$permissions]);
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->unknownId()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }

    /**
     * That an offer is still open and its hook of an end was never announced.
     *
     * @param  string  $id  The offer's public id.
     * @param  HookName  $hook  The hook of the end asked.
     */
    private function assertOpen(string $id, HookName $hook): void
    {
        $this->assertNull($this->offerRecord($id)->ended_as);
        $this->assertSame([], $this->hooksWith($hook, 'teachingOfferId', $id));
    }
}
