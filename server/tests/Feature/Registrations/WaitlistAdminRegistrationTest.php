<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Registrations\WaitlistReader;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyColumnChecks;

/**
 * An admin's or a key's registration of a person takes that person's place on the waiting list
 * (docs/design.md EVT-31, EVT-3): a live offer the person holds is accepted, naming the admin as who acted
 * or the key, and its seat is theirs and offered to nobody else; a place waiting with no offer
 * ends, and those behind it move up; and the admin's own place and offer at the same session are left as
 * they were.
 */
final class WaitlistAdminRegistrationTest extends WaitlistTestCase
{
    public function test_an_admin_registers_a_person_who_holds_a_live_offer_and_takes_the_offered_seat(): void
    {
        [$session, [$registration]] = $this->fullClass();
        $member = $this->member();
        $mine = $this->joinAs($session, $member);
        $next = (string) $this->join($session, $this->visitor())->assertStatus(201)->json('id');
        $this->cancelOne($registration);
        $this->offerSeats();
        [$admin, $as] = $this->admin();

        $this->registerBy($session, $member, $as)->assertStatus(201)->assertJsonPath('registrations.0.person.id', $member->public_id);

        $entry = $this->entry($mine);
        $this->assertSame(['accepted', $admin->id], [$entry->ended_as?->value, $entry->ended_by_person_id], 'The offer is accepted, by the admin.');
        $this->assertSame(1, $this->registered($session, $member));
        $this->offerSeats();
        $this->assertNull($this->entry($next)->offer_expires_at, 'The seat is the person\'s, and nobody else is offered it.');
    }

    public function test_an_admin_registers_a_person_waiting_with_no_offer_and_the_next_in_line_moves_up(): void
    {
        [$session] = $this->fullClass();
        $member = $this->member();
        $mine = $this->joinAs($session, $member);
        $next = (string) $this->join($session, $this->visitor())->assertStatus(201)->json('id');
        $this->more($session, 4);
        [$admin, $as] = $this->admin();
        $reader = $this->app->make(WaitlistReader::class);
        $this->assertSame(2, $reader->positionsOf([$this->entry($next)])[$this->entry($next)->id]);

        $this->registerBy($session, $member, $as)->assertStatus(201);

        $entry = $this->entry($mine);
        $this->assertSame(['accepted', $admin->id], [$entry->ended_as?->value, $entry->ended_by_person_id]);
        $this->assertSame(1, $reader->positionsOf([$this->entry($next)])[$this->entry($next)->id], 'The next in line moves up.');
        $this->assertSame(1, $this->registered($session, $member));
    }

    public function test_an_admin_registers_a_child_who_holds_a_live_offer_of_their_own(): void
    {
        [$session, [$registration]] = $this->fullClass();
        $child = $this->people->withSignIn(14);
        $mine = $this->joinAs($session, $child);
        $this->cancelOne($registration);
        $this->offerSeats();
        [$admin, $as] = $this->admin();

        $this->registerBy($session, $child, $as)->assertStatus(201);

        $this->assertSame(['accepted', $admin->id], [$this->entry($mine)->ended_as?->value, $this->entry($mine)->ended_by_person_id]);
        $this->assertSame(1, $this->registered($session, $child));
    }

    public function test_the_admins_own_place_and_offer_at_the_same_event_are_untouched(): void
    {
        [$session, [$registration]] = $this->fullClass();
        [$admin, $as] = $this->admin();
        $own = $this->joinAs($session, $admin);
        $member = $this->member();
        $theirs = $this->joinAs($session, $member);
        $this->cancelOne($registration);
        $this->offerSeats();
        $offered = $this->entry($own)->offer_expires_at;
        $this->assertNotNull($offered);
        $this->more($session, 3);

        $this->registerBy($session, $member, $as)->assertStatus(201);

        $this->assertNull($this->entry($own)->ended_at, 'The admin keeps their place.');
        $this->assertEquals($offered, $this->entry($own)->offer_expires_at, 'And their offer.');
        $this->assertSame('accepted', $this->entry($theirs)->ended_as?->value);
        $this->assertSame(0, $this->registered($session, $admin));
    }

    public function test_a_key_registers_a_person_who_holds_a_live_offer_and_the_offer_is_accepted_naming_the_key(): void
    {
        [$session, [$registration]] = $this->fullClass();
        $member = $this->member();
        $mine = $this->joinAs($session, $member);
        $this->cancelOne($registration);
        $this->offerSeats();
        $made = $this->key();

        $this->registerBy($session, $member, ['MH-Integration-Key' => $made->text->text()])->assertStatus(201);

        $entry = $this->entry($mine);
        $this->assertSame(['accepted', null, $made->key->id], [$entry->ended_as?->value, $entry->ended_by_person_id, $entry->ended_by_integration_key_id]);
        KeyColumnChecks::assertHeld($this, $this->app, 'session_waitlist_entries', $entry->id, 'ended', $member->id);
        $this->assertSame(1, $this->registered($session, $member));
    }

    /**
     * An admin signed in who registers people and sees them.
     *
     * @return array{0: Person, 1: array<string, string>} The admin, and the headers of their calls.
     */
    private function admin(): array
    {
        return $this->signedIn([Permission::EventsSessionPurchaseDelete, Permission::EventsRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsRegistrationCancel]);
    }

    /**
     * A key that registers people and sees them, made as the integration keys part makes one.
     */
    private function key(): MadeKey
    {
        $permissions = [Permission::EventsSessionPurchaseDelete, Permission::EventsRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsRegistrationCancel];
        $maker = $this->people->person();
        $this->grantPermissionsTo($maker, [Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, ...$permissions]);

        return DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Waiting list key '.$this->unknownId()->value, $permissions, null, null, $maker->publicId()));
    }

    /**
     * A person signed in joins a session's waiting list; the place's id.
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  The person.
     */
    private function joinAs(Session $session, Person $person): string
    {
        [, $as] = $this->signedIn(person: $person);

        return (string) $this->join($session, [], $as)->assertStatus(201)->json('id');
    }

    /**
     * Raise a session's limit, its program's, without running the job that offers the seats.
     *
     * @param  Session  $session  The session.
     * @param  int  $seats  Its new limit.
     */
    private function more(Session $session, int $seats): void
    {
        $this->programSeats($session, $seats);
    }

    /**
     * Register a person for a session as an admin or a key does, at no charge.
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  The person.
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    private function registerBy(Session $session, Person $person, array $headers): TestResponse
    {
        $body = ['personId' => $person->public_id, 'reason' => 'Signed up at the front desk.', 'withoutCharge' => true];

        return $this->callOperation('POST', '/api/v1/sessions/'.$session->public_id.'/registrations', $body, [...$headers, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value]);
    }

    /**
     * How many registrations a person holds at a session.
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  The person.
     */
    private function registered(Session $session, Person $person): int
    {
        return $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $person->id)->count();
    }
}
