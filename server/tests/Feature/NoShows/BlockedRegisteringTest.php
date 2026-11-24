<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Contracts\NoShows\NoShows;
use App\Contracts\NoShows\RegistrationBlocks;
use App\Contracts\People\Guardianships;
use App\Enums\Catalogue\Permission;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\NoShows\NoShowsTable;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A person blocked from registering is refused at every way to register for themselves, and anyone
 * who registers them is refused too (docs/design.md EVT-21, EVT-12, EVT-40): the person themselves, a
 * guardian for a blocked child, an admin, an integration key in the admin's words, with an event walk-in
 * code, on the waitlist and taking an offer, each until the block ends and not a second after. A blocked guardian registers a child who is not
 * blocked. A block waiting, declined, withdrawn or ended early refuses nothing, what the person holds
 * stays theirs, an open purchase completes, and registering works while the migration of the no-shows'
 * records is pending. Access to a class, so each protection has its test.
 */
final class BlockedRegisteringTest extends BlockedRegisteringTestCase
{
    public function test_a_blocked_person_is_refused_registering_themselves_until_the_block_ends_and_registers_a_second_after(): void
    {
        $member = $this->member();
        $block = $this->block($member);
        $event = $this->openClass(seats: 5, nonmember: 0, member: 0);
        [, $as] = $this->signedIn(person: $member);
        $path = '/api/v1/people/'.$member->public_id.'/eventRegistrations';

        $refused = $this->callOperation('POST', $path, ['eventId' => $event->public_id], [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);

        $this->assertBlocked($refused, "You can't register for classes until {$this->dayOf($block)}.", $block, ['personId' => 'Blocked from registering.']);
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('yours.mayRegister', false)->assertJsonPath('yours.missing.code', 'registrationBlocked')->assertJsonPath('yours.missing.words', "You can't register for classes until {$this->dayOf($block)}.");
        $this->assertSame(0, $this->stored(Registration::class)->where('event_id', $event->id)->count(), 'A refused call writes nothing.');
        $this->assertNotNull($block->ends_at);
        $this->travelTo($block->ends_at->subSecond());
        $this->assertSame(422, $this->callOperation('POST', $path, ['eventId' => $event->public_id], [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value])->getStatusCode(), 'Refused up to its end.');

        $this->travelTo($block->ends_at->addSecond());

        $this->callOperation('POST', $path, ['eventId' => $event->public_id], [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value])->assertStatus(201);
    }

    public function test_a_guardian_is_refused_for_a_blocked_child_and_a_blocked_guardian_registers_a_child_who_is_not(): void
    {
        $event = $this->openClass(seats: 5, nonmember: 0, member: 0);
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        $other = $this->people->person(14);
        $this->assertTrue($this->app->make(Guardianships::class)->add($guardian, $other));
        $childBlock = $this->block($child);
        [, $as] = $this->signedIn(person: $guardian);

        $refused = $this->callOperation('POST', '/api/v1/people/'.$child->public_id.'/eventRegistrations', ['eventId' => $event->public_id], [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);

        $this->assertBlocked($refused, "{$child->display_name} can't register for classes until {$this->dayOf($childBlock)}.", $childBlock, ['personId' => 'Blocked from registering.']);
        $this->block($guardian);
        $this->callOperation('POST', '/api/v1/people/'.$other->public_id.'/eventRegistrations', ['eventId' => $event->public_id], [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value])->assertStatus(201);
        $this->assertSame(1, $this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $other->id)->count());
    }

    public function test_an_admin_is_refused_registering_a_blocked_person_and_told_to_end_the_block_first(): void
    {
        $member = $this->member();
        $block = $this->block($member);
        $event = $this->openClass(seats: 5, nonmember: 0, member: 0);
        [, $asAdmin] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $refused = $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/registrations', ['personId' => $member->public_id, 'reason' => 'Asked at the front desk.', 'withoutCharge' => true], [...$asAdmin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value]);

        $this->assertBlocked($refused, "{$member->display_name} can't register for classes until {$this->dayOf($block)}. End their block first, then register them.", $block, ['personId' => 'Blocked from registering.']);
    }

    public function test_a_key_is_refused_registering_a_blocked_person_with_the_admins_words(): void
    {
        $member = $this->member();
        $block = $this->block($member);
        $event = $this->openClass(seats: 5, nonmember: 0, member: 0);
        $maker = $this->people->person();
        $this->give($maker, [Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Registrations key '.$this->unknownId()->value, [Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], null, null, $maker->publicId()));

        $refused = $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/registrations', ['personId' => $member->public_id, 'reason' => 'Asked through the sign-up form.', 'withoutCharge' => true], ['MH-Integration-Key' => $made->text->text(), 'Idempotency-Key' => 'key-'.$this->unknownId()->value]);

        $this->assertBlocked($refused, "{$member->display_name} can't register for classes until {$this->dayOf($block)}. End their block first, then register them.", $block, ['personId' => 'Blocked from registering.']);
        $this->assertSame(0, $this->stored(Registration::class)->where('event_id', $event->id)->count(), 'A refused call writes nothing.');
    }

    public function test_an_event_walk_in_code_lifts_no_block_at_its_read_its_registration_or_its_purchase(): void
    {
        $member = $this->member();
        $event = $this->openClass(seats: 1, nonmember: 0, member: 0);
        $this->registrations->registered($event, $this->member());
        $code = $this->code($event);
        $block = $this->block($member);
        $words = "You can't register for classes until {$this->dayOf($block)}.";

        $this->readCode($code['id'], $code['secret'], $member)->assertStatus(200)->assertJsonPath('yours.mayRegister', false)->assertJsonPath('yours.missing.code', 'registrationBlocked')->assertJsonPath('yours.missing.words', $words);
        $this->assertBlocked($this->registerWith($member, $event, $code, ['expectedTotal' => ['amount' => 0, 'currency' => self::CURRENCY]]), $words, $block, ['personId' => 'Blocked from registering.']);
        $this->assertBlocked($this->buyWith($event, $code, $member), $words, $block, ['personId' => 'Blocked from registering.']);
        $this->assertSame(1, $this->stored(Registration::class)->where('event_id', $event->id)->count());
    }

    public function test_a_blocked_person_is_refused_buying_a_seat_joining_a_waitlist_and_taking_an_offer(): void
    {
        [$event, [$registration]] = $this->fullClass();
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $waiting = $this->member();
        [, $asWaiting] = $this->signedIn(person: $waiting);
        $id = (string) $this->join($event, [], $asWaiting)->assertStatus(201)->json('id');
        $open = $this->openClass(seats: 3);
        $memberBlock = $this->block($member);
        $waitingBlock = $this->block($waiting);
        $words = "You can't register for classes until {$this->dayOf($memberBlock)}.";

        $this->assertBlocked($this->buy($open, [], $as), $words, $memberBlock, ['personId' => 'Blocked from registering.']);
        $this->assertBlocked($this->join($event, [], $as), $words, $memberBlock, []);
        $this->cancelOne($registration);
        $this->offerSeats();
        $this->assertNotNull($this->entry($id)->offer_expires_at, 'The place is offered the seat.');
        $taken = $this->callOperation('POST', '/api/v1/eventWaitlistEntries/'.$id.'/purchases', [], [...$asWaiting, 'Idempotency-Key' => 'take-'.$this->unknownId()->value]);
        $this->assertBlocked($taken, "You can't register for classes until {$this->dayOf($waitingBlock)}.", $waitingBlock, ['personId' => 'Blocked from registering.']);
        $this->assertNull($this->entry($id)->ended_at, 'The place stays as it was.');
    }

    public function test_a_block_waiting_declined_withdrawn_or_ended_early_refuses_nothing(): void
    {
        $event = $this->openClass(seats: 10, nonmember: 0, member: 0);
        foreach (['pending', 'declined', 'withdrawn', 'endedEarly'] as $state) {
            $member = $this->member();
            $this->block($member, $state);
            [, $as] = $this->signedIn(person: $member);

            $this->answered($this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/eventRegistrations', ['eventId' => $event->public_id], [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value]), 201, "A block {$state}");
        }
    }

    public function test_what_a_blocked_person_holds_stays_and_an_open_purchase_completes(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $held = $this->registrations->registered($this->openClass(seats: 5, nonmember: 0, member: 0), $member)->registrations[0];
        $open = $this->openClass(seats: 5);
        $opened = $this->buy($open, [], $as)->assertStatus(201);

        $this->block($member);
        $registration = $this->paid($opened, $member);

        $this->assertNotNull($registration->confirmed_at, 'The purchase opened before the block completes.');
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$held->public_id, headers: $as)->assertStatus(200)->assertJsonPath('state', 'confirmed');
    }

    public function test_registering_works_while_the_migration_of_the_no_shows_records_is_pending(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $event = $this->openClass(seats: 5, nonmember: 0, member: 0);
        $typed = $this->openClass(seats: 5, nonmember: 0, member: 0);

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('DROP TABLE registration_blocks');
                DB::statement('ALTER TABLE event_registrations DROP COLUMN no_show_acknowledged_at, DROP COLUMN no_show_acknowledged_by_person_id, DROP COLUMN no_show_excused_at, DROP COLUMN no_show_excused_by_person_id, DROP COLUMN no_show_excuse_reason');
            });
            $this->app->instance(NoShowsTable::class, new NoShowsTable($this->app->make(ConnectionResolverInterface::class)));
            foreach ([NoShows::class, RegistrationBlocks::class] as $holdsTable) {
                $this->app->forgetInstance($holdsTable);
            }

            $made = $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/eventRegistrations', ['eventId' => $event->public_id], [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value])->assertStatus(201);
            $made->assertJsonPath('registrations.0.noShow', null);
            $this->buy($typed, $this->nonmember())->assertStatus(201);
            $this->callOperation('GET', '/api/v1/people/'.$member->public_id, headers: $as)->assertStatus(200)->assertJsonPath('registrationBlockedUntil', null)->assertJsonPath('noShowWarning', null);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Hold an answer to the refusal of a block: 422, its code and words, when the block ends, and the
     * field it names.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @param  string  $words  The words.
     * @param  RegistrationBlock  $block  The block that holds.
     * @param  array<string, string>  $fields  The fields it names.
     */
    private function assertBlocked(TestResponse $response, string $words, RegistrationBlock $block, array $fields): void
    {
        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('registrationBlocked', $response->json('error.code'));
        $this->assertSame($words, $response->json('error.message'));
        $this->assertSame($fields, (array) $response->json('error.fields'));
        $this->assertNotNull($block->ends_at);
        $this->assertSame($block->ends_at->utc()->format('Y-m-d\TH:i:s\Z'), $response->json('error.blockedUntil'));
    }

    /**
     * Read an event walk-in code as a person signed in.
     *
     * @param  string  $id  The code's id.
     * @param  string  $secret  Its secret.
     * @param  Person  $person  Who reads it.
     * @return TestResponse<Response>
     */
    private function readCode(string $id, string $secret, Person $person): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/eventWalkInCodes/'.$id.'?secret='.urlencode($secret), headers: $this->signedIn(person: $person)[1]);
    }
}
