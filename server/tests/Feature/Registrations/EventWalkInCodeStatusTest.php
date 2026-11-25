<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\Suspensions;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\EventPurchase;
use App\Models\Registrations\EventWalkInCode;
use App\Models\Registrations\Registration;
use App\Services\Events\EventInstructors;
use App\Support\ActedBy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\RateLimits\GuessesCountedOnce;
use Tests\Support\TableText;

/**
 * Where an event walk-in code stands, worked out each time and never stored (docs/design.md EVT-40, P6):
 * open, then ended when it runs out, when its maker presses again, when its maker is taken off the class or
 * suspended, and when attendance is submitted; paying while an open purchase or a registration not yet
 * confirmed names it, and used once a confirmed registration does, itself or through its purchase. Rows
 * that name a code are written here by hand, to reach each status alone. A press sent twice makes
 * one code; a wrong secret is answered as a code that does not exist, written as a refused credential and
 * counted once, as a failure of the class;
 * and the secret is in no table, log line, audit entry or hook after the press.
 */
final class EventWalkInCodeStatusTest extends EventWalkInCodesTestCase
{
    use GuessesCountedOnce;

    public function test_a_code_ends_when_it_runs_out_and_when_its_maker_presses_again_and_another_instructors_stays(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $second = $this->people->withSignIn();
        $this->teach($event, [$teacher, $second]);
        [, $as] = $this->signedIn(person: $teacher);
        $first = $this->press($event, $as)->assertStatus(201);
        $theirs = $this->press($event, $this->signedIn(person: $second)[1])->assertStatus(201);

        $newer = $this->press($event, $as)->assertStatus(201);
        $this->assertSame('ended', $this->statusOf($first), 'The maker\'s newer code ends their earlier one.');
        $this->assertSame('open', $this->statusOf($newer));
        $this->assertSame('open', $this->statusOf($theirs), 'Another instructor\'s code is their own.');
        $this->assertSame(['open', 'open', 'ended'], array_column((array) $this->listed($event, $as)->json('items'), 'status'));

        $this->travelTo(CarbonImmutable::now()->addSeconds(601));
        $this->assertSame('ended', $this->statusOf($newer), 'Run out.');
        $this->travelBack();
    }

    public function test_a_code_ends_when_its_maker_is_taken_off_or_suspended_or_attendance_is_submitted(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $other = $this->people->withSignIn();
        $this->teach($event, [$teacher, $other]);
        $made = $this->press($event, $this->signedIn(person: $teacher)[1])->assertStatus(201);
        $this->assertTrue($this->app->make(EventInstructors::class)->set($event, [$other]));
        $this->assertSame('ended', $this->statusOf($made), 'Taken off the class.');

        [$second, $suspended] = $this->taughtClass();
        $code = $this->press($second, $this->signedIn(person: $suspended)[1])->assertStatus(201);
        $this->app->make(Suspensions::class)->suspend($suspended, 'For the test.', ActedBy::person($this->people->withSignIn()));
        $this->assertSame('ended', $this->statusOf($code), 'Its maker is suspended.');

        [$third, $submitter] = $this->taughtClass();
        $meeting = $this->meetings($third)[0];
        $this->travelTo($meeting->starts_at->addMinutes(5));
        [, $as] = $this->signedIn(person: $submitter);
        $running = $this->press($third, $as)->assertStatus(201);
        $this->assertSame('open', $this->statusOf($running), 'A code works after the class has started.');
        $this->callOperationFromRead('POST', '/api/v1/events/'.$third->public_id.'/submitAttendance', headers: $as)->assertStatus(200);
        $this->assertSame('ended', $this->statusOf($running), 'Attendance submitted.');
        $this->travelBack();
    }

    public function test_a_registration_naming_a_code_makes_it_paying_then_used_and_canceled_it_is_open_again(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $made = $this->press($event, $this->signedIn(person: $teacher)[1])->assertStatus(201);
        $code = $this->stored(EventWalkInCode::class)->where('public_id', (string) $made->json('id'))->sole();
        $registration = $this->registered($event);
        $confirmedAt = $registration->confirmed_at;

        $this->byHand(Registration::class, $registration->id, ['event_walk_in_code_id' => $code->id, 'confirmed_at' => null]);
        $this->assertSame('paying', $this->statusOf($made), 'A registration not yet confirmed.');

        $this->byHand(Registration::class, $registration->id, ['confirmed_at' => $confirmedAt]);
        $this->assertSame('used', $this->statusOf($made));
        $listed = $this->listed($event, $this->signedIn(person: $teacher)[1])->assertStatus(200);
        $listed->assertJsonPath('items.0.status', 'used')->assertJsonCount(1, 'items.0.registrations')->assertJsonPath('items.0.registrations.0.id', $registration->public_id)->assertJsonPath('items.0.registrations.0.person.id', $this->stored(Person::class)->whereKey($registration->person_id)->sole()->public_id);
        $this->assertNotNull($listed->json('items.0.createdBy'));

        $this->byHand(Registration::class, $registration->id, ['canceled_at' => CarbonImmutable::now()]);
        $this->assertSame('open', $this->statusOf($made), 'Canceled, the code is open again for what is left of its time.');
    }

    public function test_the_list_names_the_person_who_used_a_code_only_to_a_caller_the_roster_names_them_to(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $made = $this->press($event, $this->signedIn(person: $teacher)[1])->assertStatus(201);
        $code = $this->stored(EventWalkInCode::class)->where('public_id', (string) $made->json('id'))->sole();
        $registration = $this->registered($event);
        $this->byHand(Registration::class, $registration->id, ['event_walk_in_code_id' => $code->id]);
        [, $blind] = $this->signedIn([Permission::EventsEventRosterView]);
        [, $seeing] = $this->signedIn([Permission::EventsEventRosterView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->assertSame([], $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $blind)->assertStatus(200)->json('items'), 'The roster gives this admin nobody.');
        $this->listed($event, $blind)->assertStatus(200)->assertJsonPath('items.0.status', 'used')->assertJsonPath('items.0.registrations', []);
        $this->listed($event, $seeing)->assertStatus(200)->assertJsonPath('items.0.status', 'used')->assertJsonPath('items.0.registrations.0.id', $registration->public_id);
    }

    public function test_an_open_purchase_naming_a_code_makes_it_paying_and_its_registration_used(): void
    {
        [$event, $teacher] = $this->taughtPaidEvent();
        $made = $this->press($event, $this->signedIn(person: $teacher)[1])->assertStatus(201);
        $code = $this->stored(EventWalkInCode::class)->where('public_id', (string) $made->json('id'))->sole();
        $tail = bin2hex(random_bytes(4));
        $bought = $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/purchases', ['name' => "Sample Buyer {$tail}", 'email' => "buyer-{$tail}@example.org"], ['Idempotency-Key' => 'buy-'.$this->unknownId()->value])->assertStatus(201);
        $purchaseKey = (int) DB::table('purchases')->where('public_id', (string) $bought->json('purchase.id'))->value('id');
        $this->byHand(EventPurchase::class, $this->stored(EventPurchase::class)->where('purchase_id', $purchaseKey)->sole()->id, ['event_walk_in_code_id' => $code->id]);

        $this->assertSame('paying', $this->statusOf($made), 'An open purchase.');

        $registration = $this->registrations->registered($event, $this->member())->registrations[0];
        $this->byHand(Registration::class, $registration->id, ['purchase_id' => $purchaseKey, 'confirmed_at' => CarbonImmutable::now()]);
        $this->byHand(Purchase::class, $purchaseKey, ['completed_at' => CarbonImmutable::now()]);
        $this->assertSame('used', $this->statusOf($made), 'A confirmed registration names it through its purchase.');

        $this->byHand(Registration::class, $registration->id, ['purchase_id' => null]);
        $this->byHand(Purchase::class, $purchaseKey, ['completed_at' => null, 'canceled_at' => CarbonImmutable::now()]);
        $this->assertSame('open', $this->statusOf($made), 'A purchase let go leaves it open.');
        $this->assertSame(1, $this->stored(EventPurchase::class)->where('event_walk_in_code_id', $code->id)->count());
    }

    public function test_a_press_sent_twice_makes_one_code(): void
    {
        [$event, $teacher] = $this->taughtClass();
        [, $as] = $this->signedIn(person: $teacher);
        $key = 'walk-in-'.$this->unknownId()->value;

        $first = $this->press($event, $as, $key)->assertStatus(201);
        $this->press($event, $as, $key)->assertStatus(201)->assertJsonPath('id', $first->json('id'))->assertJsonPath('secret', $first->json('secret'));
        $this->assertSame(1, $this->stored(EventWalkInCode::class)->where('event_id', $event->id)->count());
        $this->answered($this->press($event, $as, body: ['seats' => 2]), 400, 'a field it does not declare');
    }

    public function test_a_wrong_secret_is_not_found_written_once_and_counted_once_as_a_failure(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $made = $this->press($event, $this->signedIn(person: $teacher)[1])->assertStatus(201);
        $id = (string) $made->json('id');

        $this->read($id, 'NoSuchSecret0123456789')->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame(
            $this->read($this->unknownId()->value, 'NoSuchSecret0123456789')->assertStatus(404)->json('error'),
            $this->read($id, 'AnotherWrongSecret0123')->assertStatus(404)->json('error'),
            'A wrong secret is answered exactly as a code that does not exist.',
        );
        $address = $this->countGuessesOf(RateLimitClass::PublicReading);

        $this->assertEachGuessCountedOnce(
            $address,
            fn (): TestResponse => $this->read($id, 'AThirdWrongSecret01234'),
            [404, 'notFound'],
            fn (): TestResponse => $this->read($id, (string) $made->json('secret')),
            200,
            'AThirdWrongSecret01234',
        );
        $this->travelBack();
    }

    public function test_the_secret_is_in_no_table_log_line_audit_entry_or_hook_after_the_press(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $made = $this->press($event, $this->signedIn(person: $teacher)[1])->assertStatus(201);
        $secret = (string) $made->json('secret');
        $tables = array_values(array_map(strval(...), DB::table('pg_tables')->where('schemaname', 'public')->orderBy('tablename')->pluck('tablename')->all()));

        $this->assertContains('hook_outbox', $tables);
        $this->assertContains('audit_entries', $tables);
        $this->assertFalse(TableText::anyHolds($tables, $secret), 'No table holds the secret.');
        $this->assertStringNotContainsString($secret, json_encode($this->recordedLog()->entries(), JSON_THROW_ON_ERROR), 'No log line holds it.');
        $this->assertGreaterThan(0, DB::table('audit_entries')->where('record_type', 'eventWalkInCode')->count(), 'The press is audited, with who made it.');
    }
}
