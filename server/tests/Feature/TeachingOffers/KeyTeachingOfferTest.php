<?php

declare(strict_types=1);

namespace Tests\Feature\TeachingOffers;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use Tests\Support\IntegrationKeys\KeyActs;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key accepts and declines an offer to teach, the offer naming the key and no person, with the key as
 * its audit entry's actor, and a repeat ending it once (EVT-18, API-22, AUD-1).
 */
final class KeyTeachingOfferTest extends TeachingOffersTestCase
{
    use KeyActs;

    /** What deciding offers asks. */
    private const array DECIDING = [Permission::EventsTeachingOfferView, Permission::EventsTeachingOfferAccept, Permission::EventsTeachingOfferDecline, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsProgramView];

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

    /**
     * An open offer of a new instructor for a program that needs a teacher.
     *
     * @return array{0: string, 1: Person, 2: list<string>} Its id, the instructor and the starts offered.
     */
    private function madeOffer(): array
    {
        $program = $this->neededProgram();
        [$teacher, $as] = $this->teacherOf($program);
        $starts = $this->starts();
        $id = (string) $this->offer($teacher, ['programId' => $program->public_id, 'starts' => $starts, 'note' => 'Evenings suit me.'], $as)->assertStatus(201)->json('id');

        return [$id, $teacher, $starts];
    }
}
