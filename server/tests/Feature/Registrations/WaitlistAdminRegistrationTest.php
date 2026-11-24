<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Audit\MigrationWindow;
use App\Services\Events\EventBook;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Registrations\WaitlistReader;
use App\Support\Events\EventInput;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyColumnChecks;

/**
 * An admin's or a key's registration of a person takes that person's place on the waiting list
 * (docs/design.md EVT-31, EVT-3): a live offer the person holds is accepted, naming the admin as who acted
 * or the key, and its seat is theirs and offered to nobody else; a place waiting with no offer
 * ends, and those behind it move up; and the admin's own place and offer at the same event are left as
 * they were.
 */
final class WaitlistAdminRegistrationTest extends WaitlistTestCase
{
    public function test_an_admin_registers_a_person_who_holds_a_live_offer_and_takes_the_offered_seat(): void
    {
        [$event, [$registration]] = $this->fullClass();
        $member = $this->member();
        $mine = $this->joinAs($event, $member);
        $next = (string) $this->join($event, $this->visitor())->assertStatus(201)->json('id');
        $this->cancelOne($registration);
        $this->offerSeats();
        [$admin, $as] = $this->admin();

        $this->registerBy($event, $member, $as)->assertStatus(201)->assertJsonPath('registrations.0.person.id', $member->public_id);

        $entry = $this->entry($mine);
        $this->assertSame(['accepted', $admin->id], [$entry->ended_as?->value, $entry->ended_by_person_id], 'The offer is accepted, by the admin.');
        $this->assertSame(1, $this->registered($event, $member));
        $this->offerSeats();
        $this->assertNull($this->entry($next)->offer_expires_at, 'The seat is the person\'s, and nobody else is offered it.');
    }

    public function test_an_admin_registers_a_person_waiting_with_no_offer_and_the_next_in_line_moves_up(): void
    {
        [$event] = $this->fullClass();
        $member = $this->member();
        $mine = $this->joinAs($event, $member);
        $next = (string) $this->join($event, $this->visitor())->assertStatus(201)->json('id');
        $this->more($event, 4);
        [$admin, $as] = $this->admin();
        $reader = $this->app->make(WaitlistReader::class);
        $this->assertSame(2, $reader->positionOf($this->entry($next)));

        $this->registerBy($event, $member, $as)->assertStatus(201);

        $entry = $this->entry($mine);
        $this->assertSame(['accepted', $admin->id], [$entry->ended_as?->value, $entry->ended_by_person_id]);
        $this->assertSame(1, $reader->positionOf($this->entry($next)), 'The next in line moves up.');
        $this->assertSame(1, $this->registered($event, $member));
    }

    public function test_an_admin_registers_a_child_who_holds_a_live_offer_of_their_own(): void
    {
        [$event, [$registration]] = $this->fullClass();
        $child = $this->people->withSignIn(14);
        $mine = $this->joinAs($event, $child);
        $this->cancelOne($registration);
        $this->offerSeats();
        [$admin, $as] = $this->admin();

        $this->registerBy($event, $child, $as)->assertStatus(201);

        $this->assertSame(['accepted', $admin->id], [$this->entry($mine)->ended_as?->value, $this->entry($mine)->ended_by_person_id]);
        $this->assertSame(1, $this->registered($event, $child));
    }

    public function test_the_admins_own_place_and_offer_at_the_same_event_are_untouched(): void
    {
        [$event, [$registration]] = $this->fullClass();
        [$admin, $as] = $this->admin();
        $own = $this->joinAs($event, $admin);
        $member = $this->member();
        $theirs = $this->joinAs($event, $member);
        $this->cancelOne($registration);
        $this->offerSeats();
        $offered = $this->entry($own)->offer_expires_at;
        $this->assertNotNull($offered);
        $this->more($event, 3);

        $this->registerBy($event, $member, $as)->assertStatus(201);

        $this->assertNull($this->entry($own)->ended_at, 'The admin keeps their place.');
        $this->assertEquals($offered, $this->entry($own)->offer_expires_at, 'And their offer.');
        $this->assertSame('accepted', $this->entry($theirs)->ended_as?->value);
        $this->assertSame(0, $this->registered($event, $admin));
    }

    public function test_a_key_registers_a_person_who_holds_a_live_offer_and_the_offer_is_accepted_naming_the_key(): void
    {
        [$event, [$registration]] = $this->fullClass();
        $member = $this->member();
        $mine = $this->joinAs($event, $member);
        $this->cancelOne($registration);
        $this->offerSeats();
        $made = $this->key();

        $this->registerBy($event, $member, ['MH-Integration-Key' => $made->text->text()])->assertStatus(201);

        $entry = $this->entry($mine);
        $this->assertSame(['accepted', null, $made->key->id], [$entry->ended_as?->value, $entry->ended_by_person_id, $entry->ended_by_integration_key_id]);
        KeyColumnChecks::assertHeld($this, $this->app, 'event_waitlist_entries', $entry->id, 'ended', $member->id);
        $this->assertSame(1, $this->registered($event, $member));
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_the_place_is_left_waiting(): void
    {
        [$event] = $this->fullClass();
        $member = $this->member();
        $mine = $this->joinAs($event, $member);
        $made = $this->key();
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE event_waitlist_entries DROP COLUMN ended_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->registerBy($event, $member, ['MH-Integration-Key' => $made->text->text()])->assertStatus(503)->assertJsonPath('error.code', 'unavailable');

            $this->assertNull($this->entry($mine)->ended_at);
            $this->assertSame(0, $this->registered($event, $member));
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(KeyColumns::class);
        }
    }

    /**
     * An admin signed in who registers people and sees them.
     *
     * @return array{0: Person, 1: array<string, string>} The admin, and the headers of their calls.
     */
    private function admin(): array
    {
        return $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel]);
    }

    /**
     * A key that registers people and sees them, made as the integration keys part makes one.
     */
    private function key(): MadeKey
    {
        $permissions = [Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel];
        $maker = $this->people->person();
        $this->give($maker, [Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, ...$permissions]);

        return DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Waiting list key '.$this->unknownId()->value, $permissions, null, null, $maker->publicId()));
    }

    /**
     * A person signed in joins an event's waiting list; the place's id.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  The person.
     */
    private function joinAs(Event $event, Person $person): string
    {
        [, $as] = $this->signedIn(person: $person);

        return (string) $this->join($event, [], $as)->assertStatus(201)->json('id');
    }

    /**
     * Raise an event's limit, without running the job that offers the seats.
     *
     * @param  Event  $event  The event.
     * @param  int  $seats  Its new limit.
     */
    private function more(Event $event, int $seats): void
    {
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->change($event, new EventInput(['seats'], seats: $seats)));
    }

    /**
     * Register a person for an event as an admin or a key does, at no charge.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  The person.
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    private function registerBy(Event $event, Person $person, array $headers): TestResponse
    {
        $body = ['personId' => $person->public_id, 'reason' => 'Signed up at the front desk.', 'withoutCharge' => true];

        return $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/registrations', $body, [...$headers, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value]);
    }

    /**
     * How many registrations a person holds at an event.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  The person.
     */
    private function registered(Event $event, Person $person): int
    {
        return $this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $person->id)->count();
    }
}
