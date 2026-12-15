<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\SessionRegistration;
use App\Models\InstructorPay\ProgramPayArrangement;
use App\Models\InstructorPay\SessionPayArrangement;
use App\Models\InstructorPay\SessionPayShare;
use App\Models\People\Person;
use App\Services\Sessions\SessionInstructors;
use App\Support\Memberships\Money;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * Setting and reading how the instructors of a class are paid (docs/design.md INS-3, P6): each type with
 * what it needs and refused with what it does not, an amount in another currency, a class following its
 * program, with its own, cleared and with none set, `none` against none set, the shares stored, left out,
 * held to the people who teach and worked out again when they change, after attendance is submitted and
 * for a canceled session, the bounds of an amount, a percent and the number of shares, and the audit trail
 * of a change.
 */
final class PayArrangementOperationsTest extends InstructorPayTestCase
{
    public function test_each_type_is_set_with_what_it_needs_and_read_on_the_program(): void
    {
        [$session] = $this->taughtClass();
        $program = $this->programOf($session);
        [, $as] = $this->payAdmin();
        $types = [
            ['type' => 'none'],
            ['type' => 'flat', 'amount' => $this->amount(15000)],
            ['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => 'scheduled'],
            ['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => 'taught'],
            ['type' => 'perAttendee', 'amount' => $this->amount(1000)],
            ['type' => 'feePercent', 'percent' => 40, 'materialsFeeCounts' => true],
        ];

        foreach ($types as $body) {
            $whole = [...['type' => $body['type'], 'amount' => null, 'hours' => null, 'percent' => null, 'materialsFeeCounts' => null], ...$body];
            $this->assertSame($whole, $this->setProgram($program, $body, $as)->assertStatus(200)->json(), $body['type']);
            $this->assertSame($whole, $this->program($program, $as)->assertStatus(200)->json('payArrangement'), $body['type'].' read on the program');
            $this->assertSame($body['type'], $this->managed($session, $as)->json('payArrangement.type'));
        }
        $this->assertSame(1, $this->stored(ProgramPayArrangement::class)->where('program_id', $program->id)->count(), 'One arrangement for a program, changed in place.');
    }

    public function test_a_type_is_refused_without_what_it_needs_or_with_what_it_does_not_and_an_amount_in_another_currency(): void
    {
        [$session] = $this->taughtClass();
        $program = $this->programOf($session);
        [, $as] = $this->payAdmin();
        $refused = [
            'amount' => ['type' => 'none', 'amount' => $this->amount(100)],
            'hours' => ['type' => 'hourly', 'amount' => $this->amount(100)],
            'percent' => ['type' => 'hourly', 'amount' => $this->amount(100), 'hours' => 'taught', 'percent' => 10],
            'materialsFeeCounts' => ['type' => 'feePercent', 'percent' => 10],
        ];

        foreach ($refused as $field => $body) {
            $this->setProgram($program, $body, $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => [$field]]]);
            $this->setSession($session, $body, $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
        $this->setProgram($program, ['type' => 'feePercent', 'percent' => 0, 'materialsFeeCounts' => false], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['percent']]]);
        $other = $this->money(100)->currency === 'EUR' ? 'USD' : 'EUR';
        $this->setProgram($program, ['type' => 'perAttendee', 'amount' => ['amount' => 100, 'currency' => $other]], $as)->assertJsonPath('error.code', 'currencyRefused')->assertJsonStructure(['error' => ['fields' => ['amount']]]);
        $this->setSession($session, ['type' => 'perAttendee', 'amount' => ['amount' => 100, 'currency' => $other]], $as)->assertJsonPath('error.code', 'currencyRefused');
        $this->assertSame(0, $this->stored(ProgramPayArrangement::class)->where('program_id', $program->id)->count());
        $this->assertSame(0, $this->stored(SessionPayArrangement::class)->where('session_id', $session->id)->count());
    }

    public function test_a_class_follows_its_program_until_it_has_its_own_and_again_once_cleared_and_none_is_not_none_set(): void
    {
        [$session] = $this->taughtClass();
        $program = $this->programOf($session);
        [, $as] = $this->payAdmin();

        $this->managed($session, $as)->assertStatus(200)->assertJsonPath('payArrangement.type', null)->assertJsonPath('payArrangement.fromProgram', false);
        $this->setProgram($program, ['type' => 'none'], $as)->assertStatus(200);
        $this->managed($session, $as)->assertJsonPath('payArrangement.type', 'none')->assertJsonPath('payArrangement.fromProgram', true);
        $this->setProgram($program, ['type' => 'perAttendee', 'amount' => $this->amount(1200)], $as)->assertStatus(200);
        $this->managed($session, $as)->assertJsonPath('payArrangement.type', 'perAttendee')->assertJsonPath('payArrangement.amount.amount', 1200)->assertJsonPath('payArrangement.fromProgram', true);

        $this->setSession($session, ['type' => 'flat', 'amount' => $this->amount(9000)], $as)->assertStatus(200)
            ->assertJsonPath('type', 'flat')->assertJsonPath('fromProgram', false);
        $this->managed($session, $as)->assertJsonPath('payArrangement.amount.amount', 9000)->assertJsonPath('payArrangement.fromProgram', false);
        $this->setProgram($program, ['type' => 'none'], $as)->assertStatus(200);
        $this->managed($session, $as)->assertJsonPath('payArrangement.type', 'flat');

        $this->clearSession($session, $as)->assertStatus(200)->assertJsonPath('type', 'none')->assertJsonPath('fromProgram', true);
        $this->assertSame(0, $this->stored(SessionPayArrangement::class)->where('session_id', $session->id)->count());
        $this->clearSession($session, $as)->assertStatus(200)->assertJsonPath('type', 'none');

        $general = $this->sessions->event('Open night', [$this->category], SessionFixture::area($this->ground->area()), $this->at(4), ['registration' => SessionRegistration::None]);
        $this->managed($general, $as)->assertStatus(200)->assertJsonPath('payArrangement.type', null)->assertJsonPath('payArrangement.fromProgram', false)->assertJsonPath('payArrangement.shares', []);
    }

    public function test_a_share_of_a_person_the_caller_may_not_view_is_answered_as_an_id_that_names_nobody_and_nothing_is_written(): void
    {
        [$session, [$first, $second]] = $this->taughtClass(2);
        [, $as] = $this->signedIn([Permission::MoneyPayArrangementDelete, Permission::MoneyPayArrangementEdit, Permission::EventsProgramView, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $flat = ['type' => 'flat', 'amount' => $this->amount(20000)];
        $shares = static fn (string $one, string $other): array => [...$flat, 'shares' => [['personId' => $one, 'percent' => 50], ['personId' => $other, 'percent' => 50]]];

        $out = $this->setSession($session, $shares($first->public_id, $second->public_id), $as);
        $none = $this->setSession($session, $shares($this->unknownId()->value, $this->unknownId()->value), $as);

        $out->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['shares.0.personId']]]);
        $this->assertSame([$none->getStatusCode(), $none->json()], [$out->getStatusCode(), $out->json()], 'An instructor out of the caller\'s reach is answered as an id that names nobody.');
        $this->assertSame(0, $this->stored(SessionPayArrangement::class)->where('session_id', $session->id)->count());
        $this->assertSame(0, $this->stored(SessionPayShare::class)->where('session_id', $session->id)->count());
    }

    public function test_shares_are_equal_when_left_out_stored_when_sent_and_held_to_the_people_who_teach(): void
    {
        [$session, [$first, $second]] = $this->taughtClass(2);
        [, $as] = $this->payAdmin();
        $flat = ['type' => 'flat', 'amount' => $this->amount(20000)];
        $share = static fn (Person $person, int $percent): array => ['personId' => $person->public_id, 'percent' => $percent];

        $answer = $this->setSession($session, $flat, $as)->assertStatus(200)->assertJsonPath('sharesEqual', true)->json('shares');
        $this->assertSame([['personId' => $first->public_id, 'name' => $first->display_name, 'percent' => 50], ['personId' => $second->public_id, 'name' => $second->display_name, 'percent' => 50]], ApiTestCase::withoutTags($answer));
        $this->assertSame(0, $this->stored(SessionPayShare::class)->where('session_id', $session->id)->count(), 'Equal parts are worked out, never stored.');

        $this->setSession($session, [...$flat, 'shares' => [$share($second, 30), $share($first, 70)]], $as)->assertStatus(200)
            ->assertJsonPath('sharesEqual', false)->assertJsonPath('shares.0.percent', 70)->assertJsonPath('shares.1.percent', 30);
        $this->setSession($session, [...$flat, 'shares' => [$share($first, 60), $share($second, 30)]], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['shares']]]);
        $this->setSession($session, [...$flat, 'shares' => [$share($first, 100)]], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['shares']]]);
        $this->setSession($session, [...$flat, 'shares' => [$share($first, 50), $share($first, 50)]], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->setSession($session, [...$flat, 'shares' => [$share($first, 101), $share($second, -1)]], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $stranger = $this->people->withSignIn();
        $this->setSession($session, [...$flat, 'shares' => [$share($first, 50), $share($stranger, 50)]], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['shares.1.personId']]]);
        $this->managed($session, $as)->assertJsonPath('payArrangement.shares.0.percent', 70)->assertJsonPath('payArrangement.sharesEqual', false);

        // A third instructor added: the stored shares no longer name exactly who teaches, and equal parts are in force.
        $third = $this->people->withSignIn();
        $this->teach($session, [$first, $second, $third]);
        $order = $this->teachingOrder($session);
        $lowest = min($first->id, $second->id, $third->id);
        $shares = $this->managed($session, $as)->assertJsonPath('payArrangement.sharesEqual', true)->json('payArrangement.shares');
        $this->assertSame(array_map(static fn (Person $person): array => [$person->public_id, $person->id === $lowest ? 34 : 33], $order), array_map(static fn (array $one): array => [$one['personId'], $one['percent']], $shares), 'In the class\'s order, the point left over to the lowest row key.');
        $this->assertSame(2, $this->stored(SessionPayShare::class)->where('session_id', $session->id)->count(), 'Nothing is rewritten when an instructor is added.');

        // Back to the two: the stored shares name them exactly again.
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, [$first, $second]));
        $this->managed($session, $as)->assertJsonPath('payArrangement.sharesEqual', false)->assertJsonPath('payArrangement.shares.0.percent', 70);

        // One taken off: equal parts, the one left with the whole.
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, [$second]));
        $this->managed($session, $as)->assertJsonPath('payArrangement.sharesEqual', true)->assertJsonPath('payArrangement.shares', [['personId' => $second->public_id, 'name' => $second->display_name, 'percent' => 100]]);
        $this->setSession($session, [...$flat, 'shares' => [$share($second, 100)]], $as)->assertStatus(200)->assertJsonPath('sharesEqual', false)->assertJsonPath('shares.0.percent', 100);
        $this->assertSame([$second->id], array_map(intval(...), $this->stored(SessionPayShare::class)->where('session_id', $session->id)->pluck('person_id')->all()), 'The share of the one taken off is removed once the shares are sent again.');

        // Left out again: equal parts, nothing stored.
        $this->setSession($session, $flat, $as)->assertStatus(200)->assertJsonPath('sharesEqual', true);
        $this->assertSame(0, $this->stored(SessionPayShare::class)->where('session_id', $session->id)->count());
    }

    public function test_after_attendance_is_submitted_an_arrangement_in_force_stands_and_one_not_set_may_be_set_once(): void
    {
        [$set, [$teacher]] = $this->taughtClass();
        [$unset, [$other]] = $this->taughtClass();
        [, $as] = $this->payAdmin();
        $this->setProgram($this->programOf($set), ['type' => 'perAttendee', 'amount' => $this->amount(500)], $as)->assertStatus(200);
        $this->submitAttendance($set, $teacher);
        $this->submitAttendance($unset, $other);
        $body = ['type' => 'flat', 'amount' => $this->amount(10000)];

        $this->setSession($set, $body, $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->clearSession($set, $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->managed($set, $as)->assertJsonPath('payArrangement.type', 'perAttendee')->assertJsonPath('payArrangement.fromProgram', true);

        $this->clearSession($unset, $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->setSession($unset, $body, $as)->assertStatus(200)->assertJsonPath('type', 'flat');
        $this->setSession($unset, ['type' => 'none'], $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->clearSession($unset, $as)->assertStatus(409);
        $this->managed($unset, $as)->assertJsonPath('payArrangement.type', 'flat');
    }

    public function test_an_amount_below_zero_or_above_the_most_a_percent_above_100_and_nine_shares_are_refused_as_malformed(): void
    {
        [$session] = $this->taughtClass();
        $program = $this->programOf($session);
        [, $as] = $this->payAdmin();
        $refused = [
            ['amount.amount', ['type' => 'perAttendee', 'amount' => $this->amount(-1)]],
            ['amount.amount', ['type' => 'perAttendee', 'amount' => $this->amount(Money::LARGEST + 1)]],
            ['percent', ['type' => 'feePercent', 'percent' => 101, 'materialsFeeCounts' => true]],
        ];

        foreach ($refused as [$field, $body]) {
            $this->setProgram($program, $body, $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => [$field]]]);
            $this->setSession($session, $body, $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
        $this->setProgram($program, ['type' => 'perAttendee', 'amount' => $this->amount(Money::LARGEST)], $as)->assertStatus(200);
        $nine = [];
        for ($index = 0; $index <= SessionInstructors::MOST; $index++) {
            $nine[] = ['personId' => $this->unknownId()->value, 'percent' => $index === 0 ? 12 : 11];
        }
        $this->setSession($session, ['type' => 'none', 'shares' => $nine], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['shares']]]);
        $this->assertSame(0, $this->stored(SessionPayArrangement::class)->where('session_id', $session->id)->count());
        $this->assertSame(Money::LARGEST, $this->stored(ProgramPayArrangement::class)->where('program_id', $program->id)->sole()->amount);
    }

    public function test_a_canceled_class_is_changed_no_more(): void
    {
        [$session] = $this->taughtClass();
        [, $as] = $this->payAdmin();
        $this->setSession($session, ['type' => 'none'], $as)->assertStatus(200);
        [, $sessionsAdmin] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit]);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/cancel', ['reason' => 'The instructor is ill.'], $sessionsAdmin)->assertStatus(200);

        $this->setSession($session, ['type' => 'perAttendee', 'amount' => $this->amount(100)], $as)->assertStatus(409)->assertJsonPath('error.code', 'sessionCanceled');
        $this->clearSession($session, $as)->assertStatus(409)->assertJsonPath('error.code', 'sessionCanceled');
        $this->assertSame('none', $this->stored(SessionPayArrangement::class)->where('session_id', $session->id)->sole()->type);
    }

    public function test_each_change_is_audited_with_what_stood_before(): void
    {
        [$session, [$first, $second]] = $this->taughtClass(2);
        $program = $this->programOf($session);
        [$admin, $as] = $this->payAdmin();
        $this->setProgram($program, ['type' => 'hourly', 'amount' => $this->amount(2000), 'hours' => 'scheduled'], $as)->assertStatus(200);
        $this->setProgram($program, ['type' => 'hourly', 'amount' => $this->amount(2600), 'hours' => 'taught'], $as)->assertStatus(200);
        $row = $this->stored(ProgramPayArrangement::class)->where('program_id', $program->id)->sole();

        $audit = DB::table('audit_entries')->where('record_public_id', $row->public_id)->where('action', 'updated')->orderByDesc('sequence')->first();
        $this->assertNotNull($audit);
        $changes = array_column(json_decode((string) $audit->changes, true, 8, JSON_THROW_ON_ERROR), null, 'field');
        $this->assertSame([2000, 2600], [$changes['amount']['before'], $changes['amount']['after']]);
        $this->assertSame(['scheduled', 'taught'], [$changes['hours']['before'], $changes['hours']['after']]);
        $this->assertSame($admin->public_id, $audit->actor_person_id);

        $this->setSession($session, ['type' => 'none', 'shares' => [['personId' => $first->public_id, 'percent' => 80], ['personId' => $second->public_id, 'percent' => 20]]], $as)->assertStatus(200);
        $own = $this->stored(SessionPayArrangement::class)->where('session_id', $session->id)->sole()->public_id;
        $shares = $this->stored(SessionPayShare::class)->where('session_id', $session->id)->pluck('public_id')->all();
        $this->clearSession($session, $as)->assertStatus(200);
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $own)->where('action', 'deleted')->count(), 'Clearing removes the arrangement through the audit path.');
        $this->assertSame(2, DB::table('audit_entries')->whereIn('record_public_id', $shares)->where('action', 'deleted')->count(), 'And its shares.');
    }
}
