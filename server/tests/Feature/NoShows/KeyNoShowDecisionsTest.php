<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Enums\Catalogue\Permission;
use App\Models\NoShows\NoShowAppeal;
use App\Models\Registrations\Registration;
use App\Services\NoShows\NoShowAppealStandings;
use Tests\Support\IntegrationKeys\KeyActs;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key decides blocks from registering and no-shows (docs/design.md EVT-21, EVT-22, API-22,
 * AUD-1): a key given the permission approves, declines and ends a block, excuses a no-show and declines
 * an appeal, and each record names the key and no person, with the key as its audit entry's actor. A
 * repeat of the same press decides once, and an end, which is not repeated, is refused the second time. A key's
 * early end is read as ended early. The key is given only to
 * a reader who may see integration keys. A key without the permission is refused. A person's decision names
 * the person, and so does one by a personal token and one by the frontend's key beside a person's token.
 * Until the migration that keeps the key has run, a key is refused and a person's decision is taken.
 */
final class KeyNoShowDecisionsTest extends NoShowAppealsTestCase
{
    use KeyActs;

    /** What deciding blocks asks. */
    private const array DECIDING = [Permission::EventsEventRegistrationClearNoShowExcuse, Permission::EventsEventRegistrationExcuseNoShow, Permission::EventsNoShowAppealDecline, Permission::EventsRegistrationBlockApprove, Permission::EventsRegistrationBlockDecline, Permission::EventsRegistrationBlockEnd, Permission::EventsRegistrationBlockView, Permission::EventsNoShowAppealView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    public function test_a_key_approves_and_ends_a_block_once_each_and_its_end_is_read_as_ended_early(): void
    {
        $this->freezeTime();
        [$person, $block, $missed] = $this->waitingBlock();
        $made = KeysAlone::make($this->app, $this->people, self::DECIDING);
        $approving = KeysAlone::headers($made);

        $first = $this->approve($block, $approving)->assertStatus(200)->assertJsonPath('status', 'active');
        $this->assertSame($first->json(), $this->approve($block, $approving)->assertStatus(200)->json(), 'The repeat answers the first.');
        $ending = KeysAlone::headers($made);
        $this->end($block, $ending)->assertStatus(200)->assertJsonPath('status', 'ended');
        $this->end($block, $ending)->assertStatus(409)->assertJsonPath('error.code', 'registrationBlockDecided');

        $stored = $this->fresh($block);
        $this->assertSame([null, $made->key->id, null, $made->key->id], [$stored->decided_by_person_id, $stored->decided_by_integration_key_id, $stored->ended_by_person_id, $stored->ended_by_integration_key_id]);
        $this->assertActorIsTheKey($block->public_id, $made);
        $this->assertArrayHasKey($missed[1]->id, NoShowAppealStandings::endedEarly([$missed[1]->id]), 'A key\'s early end is an early end.');
        KeyColumnChecks::assertHeld($this, $this->app, 'registration_blocks', $stored->id, 'decided', $person->id);
        KeyColumnChecks::assertHeld($this, $this->app, 'registration_blocks', $stored->id, 'ended', $person->id);
        [, $seeing] = $this->signedIn([...self::DECIDING, Permission::SystemIntegrationKeyView]);
        $this->read($block, $seeing)->assertStatus(200)->assertJsonPath('decidedByIntegrationKey.id', $made->key->public_id)->assertJsonPath('endedByIntegrationKey.id', $made->key->public_id)->assertJsonPath('decidedBy', null);
        $this->read($block, $this->reader())->assertStatus(200)->assertJsonPath('decidedByIntegrationKey.id', $made->key->public_id)->assertJsonPath('endedByIntegrationKey.id', $made->key->public_id);
    }

    public function test_a_key_declines_a_block_in_its_own_name(): void
    {
        $this->freezeTime();
        [$person, $block] = $this->waitingBlock();
        $made = KeysAlone::make($this->app, $this->people, self::DECIDING);
        $headers = KeysAlone::headers($made);

        $first = $this->decline($block, $headers)->assertStatus(200)->assertJsonPath('status', 'declined');
        $this->assertSame($first->json(), $this->decline($block, $headers)->assertStatus(200)->json(), 'The repeat answers the first.');

        $stored = $this->fresh($block);
        $this->assertSame([null, $made->key->id], [$stored->decided_by_person_id, $stored->decided_by_integration_key_id]);
        $this->assertActorIsTheKey($block->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'registration_blocks', $stored->id, 'decided', $person->id);
    }

    public function test_a_key_excuses_a_no_show_in_its_own_name_and_a_clear_leaves_neither(): void
    {
        $this->freezeTime();
        [$person, , $missed] = $this->waitingBlock();
        $made = KeysAlone::make($this->app, $this->people, [...self::DECIDING, Permission::SystemIntegrationKeyView]);
        $headers = KeysAlone::headers($made);

        $first = $this->excuseThrough($missed[1], $headers)->assertStatus(200)->assertJsonPath('noShowExcuse.excusedByIntegrationKey.id', $made->key->public_id)->assertJsonPath('noShowExcuse.excusedBy', null);
        $this->assertSame($first->json(), $this->excuseThrough($missed[1], $headers)->assertStatus(200)->json(), 'The repeat answers the first.');

        $stored = $this->registration($missed[1]);
        $this->assertSame([null, $made->key->id], [$stored->no_show_excused_by_person_id, $stored->no_show_excused_by_integration_key_id]);
        $this->assertActorIsTheKey($missed[1]->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'event_registrations', $stored->id, 'no_show_excused', $person->id);
        $listed = (array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/noShows', headers: $this->reader())->assertStatus(200)->json('items');
        $excused = array_values(array_filter($listed, static fn (array $item): bool => $item['noShowExcuse'] !== null));
        $this->assertSame($made->key->public_id, $excused[0]['noShowExcuse']['excusedByIntegrationKey']['id'] ?? null, 'Given to a reader who may not read keys.');
        $this->clearThrough($missed[1], $this->decider())->assertStatus(200);
        $cleared = $this->registration($missed[1]);
        $this->assertSame([null, null, null], [$cleared->no_show_excused_at, $cleared->no_show_excused_by_person_id, $cleared->no_show_excused_by_integration_key_id]);
    }

    public function test_a_key_declines_an_appeal_in_its_own_name(): void
    {
        $this->freezeTime();
        [$person, $missed] = $this->missedOne();
        $this->appeal($missed, $this->signedIn(person: $person)[1])->assertStatus(201);
        $appeal = $this->appealOf($missed);
        $made = KeysAlone::make($this->app, $this->people, [...self::DECIDING, Permission::SystemIntegrationKeyView]);
        $key = 'decline-'.bin2hex(random_bytes(6));

        $first = $this->declineAppeal($appeal, KeysAlone::headers($made), $key)->assertStatus(200)->assertJsonPath('status', 'declined')->assertJsonPath('declinedByIntegrationKey.id', $made->key->public_id);
        $this->assertSame($first->json(), $this->declineAppeal($appeal, KeysAlone::headers($made), $key)->assertStatus(200)->json(), 'The repeat answers the first.');

        $stored = $this->stored(NoShowAppeal::class)->whereKey($appeal->id)->sole();
        $this->assertSame([null, $made->key->id], [$stored->declined_by_person_id, $stored->declined_by_integration_key_id]);
        $this->assertActorIsTheKey($appeal->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'no_show_appeals', $stored->id, 'declined', $person->id);
        $this->readAppeal($appeal, $this->reader())->assertStatus(200)->assertJsonPath('declinedByIntegrationKey.id', $made->key->public_id);
    }

    public function test_a_key_without_the_permission_is_refused_and_a_persons_decision_names_the_person(): void
    {
        $this->freezeTime();
        [, $block, $missed] = $this->waitingBlock();
        $unable = KeysAlone::make($this->app, $this->people, [Permission::EventsRegistrationBlockView, Permission::EventsNoShowAppealView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$admin, $as] = $this->signedIn(self::DECIDING);

        $this->approve($block, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->excuseThrough($missed[0], KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame('pending', $this->fresh($block)->state->value, 'Nothing is decided.');
        $this->approve($block, $as)->assertStatus(200);
        $this->end($block, $as)->assertStatus(200);
        $this->excuseThrough($missed[0], $as)->assertStatus(200);

        $stored = $this->fresh($block);
        $this->assertSame([$admin->id, null, $admin->id, null], [$stored->decided_by_person_id, $stored->decided_by_integration_key_id, $stored->ended_by_person_id, $stored->ended_by_integration_key_id]);
        $this->assertSame([$admin->id, null], [$this->registration($missed[0])->no_show_excused_by_person_id, $this->registration($missed[0])->no_show_excused_by_integration_key_id]);
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        [, $first] = $this->waitingBlock();
        [, $second] = $this->waitingBlock();
        [$holder, $token] = $this->signedInWithPersonalToken(self::DECIDING, $this->personWithFactor());
        [$beside, $as] = $this->signedIn(self::DECIDING);

        $this->decline($first, $token)->assertStatus(200);
        $this->decline($second, $this->besideFrontendKey($as))->assertStatus(200);

        $this->assertSame([$holder->id, null], [$this->fresh($first)->decided_by_person_id, $this->fresh($first)->decided_by_integration_key_id]);
        $this->assertSame([$beside->id, null], [$this->fresh($second)->decided_by_person_id, $this->fresh($second)->decided_by_integration_key_id]);
    }

    public function test_while_a_column_is_pending_a_key_is_refused_and_a_persons_decision_is_taken(): void
    {
        $this->freezeTime();
        [, $first, $firstMissed] = $this->waitingBlock();
        [, $second, $secondMissed] = $this->waitingBlock();
        $made = KeysAlone::make($this->app, $this->people, self::DECIDING);
        [$admin, $as] = $this->signedIn(self::DECIDING);

        $this->whileColumnPending('registration_blocks', 'decided_by_integration_key_id', function () use ($first, $second, $made, $as, $admin): void {
            $this->decline($first, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't decline blocks from registering with an integration key until the update finishes.");
            $this->decline($second, $as)->assertStatus(200);

            $this->assertSame('pending', $this->fresh($first)->state->value);
            $this->assertSame($admin->id, $this->fresh($second)->decided_by_person_id);
        });
        $this->whileColumnPending('event_registrations', 'no_show_excused_by_integration_key_id', function () use ($firstMissed, $secondMissed, $made, $as, $admin): void {
            $this->excuseThrough($firstMissed[0], KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
            $this->excuseThrough($secondMissed[0], $as)->assertStatus(200);

            $this->assertNull($this->registration($firstMissed[0])->no_show_excused_at);
            $this->assertSame($admin->id, $this->registration($secondMissed[0])->no_show_excused_by_person_id);
        });
    }

    /**
     * A registration as stored.
     *
     * @param  Registration  $registration  The registration.
     */
    private function registration(Registration $registration): Registration
    {
        return $this->stored(Registration::class)->whereKey($registration->id)->sole();
    }
}
