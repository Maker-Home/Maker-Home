<?php

declare(strict_types=1);

namespace Tests\Feature\TeachingOffers;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use Tests\Support\IntegrationKeys\KeyActs;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key accepts and declines an offer to teach (docs/design.md EVT-18, API-22, AUD-1): a key
 * given the permissions ends an offer, and the offer names the key and no person, with the key as its
 * audit entry's actor. A repeat of the same press ends it once. A key without the permission is refused. A
 * person's act names the person, and so does one by a personal token and one by the frontend's key beside
 * a person's token. Until the migration that keeps the key has run, a key is refused and a person's act is
 * taken. The answer shows nobody who ended it, so it gains no field.
 */
final class KeyTeachingOfferTest extends TeachingOffersTestCase
{
    use KeyActs;

    /** What deciding offers asks. */
    private const array DECIDING = [Permission::EventsTeachingOfferView, Permission::EventsTeachingOfferAccept, Permission::EventsTeachingOfferDecline, Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsCourseView];

    public function test_a_key_accepts_an_offer_once_and_it_names_the_key(): void
    {
        $this->freezeTime();
        [$id, $teacher, $starts] = $this->madeOffer();
        $made = KeysAlone::make($this->app, $this->people, self::DECIDING);
        $headers = KeysAlone::headers($made);

        $first = $this->accept($id, ['startsAt' => $starts[0]], $headers, $headers['Idempotency-Key'])->assertStatus(200)->assertJsonPath('status', 'accepted');
        $second = $this->accept($id, ['startsAt' => $starts[0]], $headers, $headers['Idempotency-Key'])->assertStatus(200);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first.');
        $stored = $this->offerRecord($id);
        $this->assertSame([null, $made->key->id], [$stored->ended_by_person_id, $stored->ended_by_integration_key_id]);
        $this->assertActorIsTheKey($id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'teaching_offers', $stored->id, 'ended', $teacher->id);
    }

    public function test_a_key_declines_an_offer_once_in_its_own_name(): void
    {
        $this->freezeTime();
        [$id, $teacher] = $this->madeOffer();
        $made = KeysAlone::make($this->app, $this->people, self::DECIDING);
        $headers = KeysAlone::headers($made);

        $first = $this->callOperationFromRead('POST', '/api/v1/teachingOffers/'.$id.'/decline', ['reason' => 'The room is taken.'], $headers)->assertStatus(200)->assertJsonPath('status', 'declined');
        $second = $this->callOperationFromRead('POST', '/api/v1/teachingOffers/'.$id.'/decline', ['reason' => 'The room is taken.'], $headers)->assertStatus(200);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first.');
        $stored = $this->offerRecord($id);
        $this->assertSame([null, $made->key->id], [$stored->ended_by_person_id, $stored->ended_by_integration_key_id]);
        $this->assertActorIsTheKey($id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'teaching_offers', $stored->id, 'ended', $teacher->id);
    }

    public function test_a_key_without_the_permission_is_refused_and_a_persons_decline_names_the_person(): void
    {
        $this->freezeTime();
        [$id] = $this->madeOffer();
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$admin, $as] = $this->eventsAdmin();

        $this->decline($id, ['reason' => 'The room is taken.'], KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->offerRecord($id)->ended_at, 'Nothing is ended.');
        $this->decline($id, ['reason' => 'The room is taken.'], $as)->assertStatus(200);

        $this->assertSame([$admin->id, null], [$this->offerRecord($id)->ended_by_person_id, $this->offerRecord($id)->ended_by_integration_key_id]);
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        [$first] = $this->madeOffer();
        [$second] = $this->madeOffer();
        [$holder, $token] = $this->signedInWithPersonalToken(self::DECIDING, $this->personWithFactor());
        [$beside, $as] = $this->signedIn(self::DECIDING);

        $this->decline($first, ['reason' => 'The room is taken.'], $token)->assertStatus(200);
        $this->decline($second, ['reason' => 'The room is taken.'], $this->besideFrontendKey($as))->assertStatus(200);

        $this->assertSame([$holder->id, null], [$this->offerRecord($first)->ended_by_person_id, $this->offerRecord($first)->ended_by_integration_key_id]);
        $this->assertSame([$beside->id, null], [$this->offerRecord($second)->ended_by_person_id, $this->offerRecord($second)->ended_by_integration_key_id]);
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_decline_is_taken(): void
    {
        $this->freezeTime();
        [$first] = $this->madeOffer();
        [$second] = $this->madeOffer();
        $made = KeysAlone::make($this->app, $this->people, self::DECIDING);
        [$admin, $as] = $this->eventsAdmin();

        $this->whileColumnPending('teaching_offers', 'ended_by_integration_key_id', function () use ($first, $second, $made, $as, $admin): void {
            $this->decline($first, ['reason' => 'The room is taken.'], KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't decline offers to teach with an integration key until the update finishes.");
            $this->decline($second, ['reason' => 'The room is taken.'], $as)->assertStatus(200);

            $this->assertNull($this->offerRecord($first)->ended_at);
            $this->assertSame($admin->id, $this->offerRecord($second)->ended_by_person_id);
        });
    }

    /**
     * An open offer of a new instructor for a course that needs a teacher.
     *
     * @return array{0: string, 1: Person, 2: list<string>} Its id, the instructor and the starts offered.
     */
    private function madeOffer(): array
    {
        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        $starts = $this->starts();
        $id = (string) $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $starts, 'note' => 'Evenings suit me.'], $as)->assertStatus(201)->json('id');

        return [$id, $teacher, $starts];
    }
}
