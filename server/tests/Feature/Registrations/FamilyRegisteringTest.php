<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SuspensionRepository;
use App\Enums\NoShows\RegistrationBlockState;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\ProgramAudience;
use App\Http\Middleware\ResolveInputIds;
use App\Models\Ledger\Invoice;
use App\Models\NoShows\RegistrationBlock;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Ledger\LedgerReader;
use App\Services\Registrations\RegistrationLinks;
use App\Services\Registrations\WaitlistLinks;
use App\Support\ActedBy;
use App\Support\People\NewPerson;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * Registering a family (docs/design.md EVT-3, AGE-6, PRM-15, EVT-40): any adult of a household ticks
 * anyone who has a place in it, adults and children alike, and pays once from their own saved method, for
 * the amount they were shown. The one rule of who may be named is the permission function's
 * relationships, read at the call; a person under 18, one with no date of birth on record, a person outside
 * the household and one whose place ended register nobody else, each answered exactly as an id that names
 * nobody, and nothing is written. Each person is checked and refused by name. The session's read names the other people the caller may register, adults first, and
 * a list's rows do not.
 * A code at a full class seats the family; an offer of the waiting list takes `attendeeIds`. Whoever
 * registered and paid a seat cancels it, as its person does; the household's payer who did not register it
 * does not.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class FamilyRegisteringTest extends WalkInsTestCase
{
    public function test_a_payer_registers_themselves_an_adult_and_a_child_on_one_invoice_and_one_charge(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $child] = $this->family();
        $session = $this->openClass(seats: 5);

        $made = $this->registerFor($payer, $payer, $session, [$adult, $child]);

        $this->answered($made, 201, 'a payer, an adult and a child');
        $registrations = $this->stored(Registration::class)->where('session_id', $session->id)->orderBy('id')->get();
        $this->assertSame([$payer->id, $adult->id, $child->id], $registrations->pluck('person_id')->all());
        $this->assertSame([$payer->id], array_values(array_unique($registrations->pluck('registered_by_person_id')->all())));
        $this->assertSame(['member', 'nonmember', 'nonmember'], $registrations->pluck('price_for')->map(static fn (mixed $for): string => $for instanceof \BackedEnum ? (string) $for->value : (string) $for)->all(), 'Each seat at its own person\'s price.');
        $this->assertSame(1, $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->count());
        $charge = $this->stored(Charge::class)->where('person_id', $payer->id)->sole();
        $this->assertInstanceOf(Charge::class, $charge);
        $this->assertSame($this->quoted($payer, [$payer, $adult, $child], $session)['amount'], $charge->amount);
    }

    public function test_an_adult_who_is_not_the_payer_registers_the_payer_and_only_their_own_method_is_charged(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->family();
        $session = $this->openClass(seats: 5);

        $this->answered($this->registerFor($adult, $adult, $session, [$payer]), 201, 'an adult and the payer');

        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $adult->id)->count());
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'The payer\'s method is untouched.');
    }

    public function test_the_path_names_another_adult_and_the_caller_does_not_attend(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->family();
        $session = $this->openClass(seats: 5);

        $this->answered($this->registerFor($payer, $adult, $session, []), 201, 'the payer registers the adult alone');

        $this->assertSame([$adult->id], $this->stored(Registration::class)->where('session_id', $session->id)->pluck('person_id')->all());
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'The caller pays.');
    }

    public function test_who_may_not_be_named_is_answered_as_an_id_that_names_nobody_and_nothing_is_written(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult, 'minor' => $child] = $this->family();
        $session = $this->openClass(seats: 9);
        $stranger = $this->member();
        $left = $this->people->person(40);
        $this->assertTrue($this->app->make(HouseholdRepository::class)->add($household, $left));
        $this->assertTrue($this->app->make(HouseholdRepository::class)->remove($household, $left));
        $undated = $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Sample Undated '.bin2hex(random_bytes(3)), email: 'undated-'.bin2hex(random_bytes(3)).'@example.org'));
        $this->assertTrue($this->app->make(HouseholdRepository::class)->add($household, $undated));
        $this->savedFake($undated, $this->plugin, 'succeeded');

        $cases = [
            'a person outside the household' => [$payer, [$stranger]],
            'a person whose place ended' => [$payer, [$left]],
            'a person under 18' => [$child, [$payer]],
            'a person with no date of birth' => [$undated, [$adult]],
        ];
        $nobody = new Person;
        $nobody->public_id = $this->unknownId()->value;
        $free = ['expectedTotal' => ['amount' => 0, 'currency' => self::CURRENCY]];
        foreach ($cases as $who => [$caller, $named]) {
            $refused = $this->registerFor($caller, $caller, $session, $named, $free);
            $none = $this->registerFor($caller, $caller, $session, [$nobody], $free);
            $this->answered($refused, 422, $who);
            $this->assertSame('unknownReference', $refused->json('error.code'), $who);
            $this->assertArrayHasKey('attendeeIds.0', (array) $refused->json('error.fields'), $who);
            $this->assertSame([$none->getStatusCode(), $none->json()], [$refused->getStatusCode(), $refused->json()], "{$who}: answered as an id that names nobody.");
        }
        $this->assertSame(0, $this->stored(Registration::class)->where('session_id', $session->id)->count(), 'Nothing is written.');
        $this->assertSame(0, $this->stored(Charge::class)->whereIn('person_id', [$payer->id, $child->id, $undated->id])->count(), 'Nothing is charged.');
    }

    public function test_one_registered_already_is_refused_by_name_and_nothing_is_charged(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->family();
        $session = $this->openClass(seats: 5);
        $this->registrations->registered($session, $adult);

        $refused = $this->registerFor($payer, $payer, $session, [$adult]);

        $this->answered($refused, 409, 'an adult registered already');
        $this->assertSame('alreadyRegistered', $refused->json('error.code'));
        $this->assertArrayHasKey('attendeeIds.0', (array) $refused->json('error.fields'));
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
    }

    public function test_a_total_that_leaves_a_person_out_is_refused_price_changed(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->family();
        $session = $this->openClass(seats: 5);

        $refused = $this->registerFor($payer, $payer, $session, [$adult], ['expectedTotal' => $this->quoted($payer, [$payer], $session)]);

        $this->answered($refused, 409, 'the amount of one seat for two');
        $this->assertSame('priceChanged', $refused->json('error.code'));
        $this->assertSame(0, $this->stored(Registration::class)->where('session_id', $session->id)->count());
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
    }

    public function test_the_price_quote_prices_a_household_adult_and_refuses_a_stranger(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->family();
        $session = $this->openClass(seats: 5);
        $as = $this->signedIn(person: $payer)[1];
        $item = static fn (Person $person): array => ['items' => [['type' => 'classSeat', 'thingId' => $session->public_id, 'personId' => $person->public_id]]];

        $this->callOperationFromRead('POST', '/api/v1/quotePrice', $item($adult), $as)->assertStatus(200);
        $refused = $this->callOperationFromRead('POST', '/api/v1/quotePrice', $item($this->member()), $as);

        $this->assertNotSame(200, $refused->getStatusCode(), 'A stranger is not priced.');
    }

    public function test_a_purchase_naming_another_adult_asks_nothing_for_them_to_sign(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->family();
        $session = $this->openClass(seats: 5, agreementsAsked: true);

        $opened = $this->buy($session, ['attendeeIds' => [$adult->public_id]], $this->signedIn(person: $payer)[1]);

        $this->answered($opened, 201, 'a purchase for the payer and an adult');
        $asked = (array) $opened->json('agreements');
        foreach ($asked as $one) {
            $this->assertIsArray($one);
            $this->assertNotSame(1, $one['attendee'] ?? null, 'Nothing is asked for another adult.');
        }
    }

    public function test_a_code_at_a_full_class_seats_a_member_an_adult_and_a_child_and_a_guest_is_refused(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $child] = $this->family();
        $session = $this->openClass(seats: 1);
        $this->registrations->registered($session, $this->member());
        $code = $this->code($session);
        $ids = [$adult->public_id, $child->public_id];

        $guest = $this->registerWith($payer, $session, $code, ['attendeeIds' => $ids, 'guestCount' => 1, 'expectedTotal' => ['amount' => 0, 'currency' => self::CURRENCY]]);
        $this->answered($guest, 400, 'a guest with a code');
        $this->assertSame('A walk-in code seats the person and the people registered with them, so no guest comes with it.', $guest->json('error.fields.guestCount'));

        $made = $this->registerWith($payer, $session, $code, ['attendeeIds' => $ids, 'expectedTotal' => $this->quoted($payer, [$payer, $adult, $child], $session)]);

        $this->answered($made, 201, 'a family with one code');
        $this->assertCount(3, (array) $made->json('registrations'));
        $this->work();
        $this->assertSame('used', $this->statusOf($code));
    }

    public function test_child_ids_is_refused_as_a_field_it_does_not_take(): void
    {
        ['payer' => $payer, 'minor' => $child] = $this->family();
        $session = $this->openClass(seats: 5);

        $refused = $this->registerFor($payer, $payer, $session, [], ['childIds' => [$child->public_id]]);

        $this->answered($refused, 400, 'the old field');
        $this->assertSame(['childIds.0'], array_keys((array) $refused->json('error.fields')));
    }

    public function test_the_read_names_the_others_adults_first_with_what_is_missing_and_a_list_does_not(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $child] = $this->family();
        $session = $this->openClass(seats: 5);
        $this->registrations->registered($session, $adult);
        $as = $this->signedIn(person: $payer)[1];

        $others = (array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->json('yours.others');

        $this->assertSame([$adult->public_id, $child->public_id], array_column(array_column($others, 'person'), 'id'), 'Adults first.');
        $this->assertSame([false, true], array_column($others, 'under18'));
        $this->assertSame([false, true], array_column($others, 'mayRegister'));
        $this->assertSame('alreadyRegistered', $others[0]['missing']['code'] ?? null);
        $this->assertSame([], $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $this->signedIn(person: $child)[1])->assertStatus(200)->json('yours.others'), 'A person under 18 registers nobody else.');
        $listed = (array) $this->callOperation('GET', '/api/v1/sessions', headers: $as)->assertStatus(200)->json('items');
        foreach ($listed as $row) {
            $this->assertIsArray($row);
            $this->assertArrayNotHasKey('others', (array) ($row['yours'] ?? []), 'Not in a list\'s row.');
        }
    }

    public function test_whoever_registered_a_seat_cancels_it_and_the_payer_who_did_not_is_refused(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult] = $this->family();
        $session = $this->openClass(seats: 5);
        $other = $this->people->person(45);
        $this->assertTrue($this->app->make(HouseholdRepository::class)->add($household, $other));
        $this->savedFake($other, $this->plugin, 'succeeded');
        $this->answered($this->registerFor($adult, $other, $session, []), 201, 'an adult registers another');
        $this->work();
        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $other->id)->sole();
        $this->assertInstanceOf(Registration::class, $registration);

        $third = $this->people->person(38);
        $this->assertTrue($this->app->make(HouseholdRepository::class)->add($household, $third));

        $byPayer = $this->cancelAs($registration, $payer);
        $this->assertSame([403, 'permissionMissing'], [$byPayer->getStatusCode(), $byPayer->json('error.code')], 'The household\'s payer did not register it.');
        $byThird = $this->cancelAs($registration, $third);
        $this->assertSame([403, 'permissionMissing'], [$byThird->getStatusCode(), $byThird->json('error.code')], 'Another adult of the household did not register it.');
        $this->answered($this->cancelAs($registration, $adult), 200, 'whoever registered it cancels it');

        $this->assertNotNull($registration->refresh()->canceled_at);
        $this->assertSame(0, $this->owedBy($adult), 'Nothing is owed.');
        $refund = $this->stored(RefundOrder::class)->whereKey($registration->refund_order_id)->sole();
        $this->assertInstanceOf(RefundOrder::class, $refund);
        $this->assertSame($adult->id, $refund->person_id, 'What is given back goes to whoever paid, the registrar.');
    }

    public function test_a_child_whom_the_class_takes_only_with_a_guardian_is_refused_with_another_adult_and_registered_with_the_guardian(): void
    {
        ['payer' => $guardian, 'adult' => $adult, 'minor' => $child] = $this->family();
        $session = $this->openClass(seats: 5, lines: [['fromAge' => 0, 'line' => AgeLine::WithGuardian], ['fromAge' => 18, 'line' => AgeLine::Alone]]);

        $refused = $this->registerFor($adult, $adult, $session, [$child]);

        $this->answered($refused, 422, 'a child with an adult who is not their guardian');
        $this->assertSame('guardianNeeded', $refused->json('error.code'));
        $this->assertArrayHasKey('attendeeIds.0', (array) $refused->json('error.fields'));
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $adult->id)->count());
        $this->answered($this->registerFor($adult, $adult, $session, [$guardian, $child]), 201, 'the child with their guardian');
        $this->assertSame(3, $this->stored(Registration::class)->where('session_id', $session->id)->count());
    }

    public function test_a_blocked_adult_and_one_lacking_a_certification_are_refused_by_name_and_nothing_is_charged(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->family();
        $block = $this->blockOf($adult);

        $open = $this->openClass(seats: 5);
        $blocked = $this->registerFor($payer, $payer, $open, [$adult]);

        $this->answered($blocked, 422, 'a blocked adult');
        $this->assertSame('registrationBlocked', $blocked->json('error.code'));
        $this->assertArrayHasKey('attendeeIds.0', (array) $blocked->json('error.fields'));
        $this->assertStringNotContainsString('missed', strtolower((string) $blocked->json('error.message')), 'The household learns until when, never why.');
        $this->assertNotNull($block->ends_at);

        ['payer' => $other, 'adult' => $uncertified] = $this->family();
        $requiring = $this->requiringClass();
        $refused = $this->registerFor($other, $uncertified, $requiring, [], ['expectedTotal' => ['amount' => 0, 'currency' => self::CURRENCY]]);
        $this->answered($refused, 422, 'an adult who lacks the certification');
        $this->assertSame('certificationRequired', $refused->json('error.code'));
        $this->assertStringContainsString($uncertified->display_name, (string) $refused->json('error.message'), 'Refused by name.');
        $this->assertSame(0, $this->stored(Charge::class)->whereIn('person_id', [$payer->id, $other->id])->count(), 'Nothing is charged.');
        $this->assertSame(0, $this->stored(Registration::class)->whereIn('session_id', [$open->id, $requiring->id])->count(), 'Nothing is written.');
    }

    public function test_an_offer_is_taken_with_attendee_ids_and_child_ids_is_refused(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->family();
        [$session, $held] = $this->fullClass(seats: 2);
        $as = $this->signedIn(person: $payer)[1];
        $place = (string) $this->join($session, ['quantity' => 2], $as)->assertStatus(201)->json('id');
        foreach ($held as $registration) {
            $this->cancelOne($registration);
        }
        $this->offerSeats();
        $take = fn (array $body): TestResponse => $this->callOperation('POST', '/api/v1/sessionWaitlistEntries/'.$place.'/purchases', $body, [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value]);

        $old = $take(['childIds' => [$adult->public_id]]);
        $this->answered($old, 400, 'the old field');
        $this->assertSame(['childIds.0'], array_keys((array) $old->json('error.fields')));

        $taken = $take(['attendeeIds' => [$adult->public_id]]);

        $this->answered($taken, 201, 'the offer taken for the payer and an adult');
        $this->assertSame(2, $taken->json('purchase.quantity'));
    }

    public function test_a_suspended_adult_is_refused_by_name_both_ways_as_a_block_is_and_nothing_is_charged(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->family();
        $session = $this->openClass(seats: 5);
        $shown = $this->quoted($payer, [$payer, $adult], $session);
        $alone = $this->quoted($payer, [$adult], $session);
        $this->app->make(SuspensionRepository::class)->suspend($adult, 'Sample private reason.', ActedBy::person($this->people->withSignIn()));

        foreach (['by attendeeIds' => [$payer, [$adult], $shown, 'attendeeIds.0'], 'by the path' => [$adult, [], $alone, 'personId']] as $way => [$path, $others, $total, $field]) {
            $refused = $this->registerFor($payer, $path, $session, $others, ['expectedTotal' => $total]);
            $this->answered($refused, 422, $way);
            $this->assertSame('registrationBlocked', $refused->json('error.code'), $way);
            $this->assertSame($adult->display_name.' can\'t register for classes.', $refused->json('error.message'), $way);
            $this->assertNull($refused->json('error.blockedUntil'), 'It holds until lifted.');
            $this->assertArrayHasKey($field, (array) $refused->json('error.fields'), $way);
            $this->assertSaysNotWhy((string) json_encode($refused->json('error')), $way);
        }
        $this->assertSame(0, $this->stored(Registration::class)->where('session_id', $session->id)->count(), 'Nothing is written.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'Nothing is charged.');
        $others = (array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $this->signedIn(person: $payer)[1])->assertStatus(200)->json('yours.others');
        $theirs = array_values(array_filter($others, static fn (mixed $other): bool => is_array($other) && ($other['person']['id'] ?? null) === $adult->public_id))[0] ?? [];
        $this->assertFalse($theirs['mayRegister'] ?? true);
        $this->assertSame('registrationBlocked', $theirs['missing']['code'] ?? null);
        $this->assertSaysNotWhy((string) json_encode($theirs), 'the read');
    }

    public function test_a_guardian_outside_the_household_learns_only_that_a_suspended_child_cannot_be_registered_and_until_when(): void
    {
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        $this->savedFake($guardian, $this->plugin, 'succeeded');
        $session = $this->openClass(seats: 5);
        $total = $this->quoted($guardian, [$child], $session);
        $until = CarbonImmutable::now()->addDays(5);
        $this->app->make(SuspensionRepository::class)->suspend($child, 'Sample private reason.', ActedBy::person($this->people->withSignIn()), $until);

        $read = (array) $this->callOperation('GET', '/api/v1/people/'.$child->public_id, headers: $this->signedIn(person: $guardian)[1])->assertStatus(200)->json();
        $this->assertArrayNotHasKey('status', $read, 'The guardian has no place in the child\'s household, so is not told their standing.');

        $refused = $this->registerFor($guardian, $child, $session, [], ['expectedTotal' => $total]);

        $this->answered($refused, 422, 'a suspended child');
        $this->assertSame('registrationBlocked', $refused->json('error.code'));
        $this->assertStringStartsWith($child->display_name.' can\'t register for classes until ', (string) $refused->json('error.message'));
        $this->assertNotNull($refused->json('error.blockedUntil'), 'Until when.');
        $this->assertSaysNotWhy((string) json_encode($refused->json('error')), 'the refusal');
        $this->assertSame(0, $this->stored(Registration::class)->where('session_id', $session->id)->count(), 'Nothing is written.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $guardian->id)->count(), 'Nothing is charged.');
    }

    public function test_a_single_purpose_link_registers_nobody_on_the_family_account(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->family();
        $stranger = $this->member();
        [$session, $held] = $this->fullClass(seats: 2);
        $place = (string) $this->join($session, ['quantity' => 2], $this->signedIn(person: $payer)[1])->assertStatus(201)->json('id');
        foreach ($held as $registration) {
            $this->cancelOne($registration);
        }
        $this->offerSeats();
        $token = $this->exchanged($this->secretIn((string) $this->app->make(WaitlistLinks::class)->link($this->entry($place)), WaitlistLinks::PATH));
        $take = fn (Person $named): TestResponse => $this->callOperation('POST', '/api/v1/sessionWaitlistEntries/'.$place.'/purchases', ['attendeeIds' => [$named->public_id]], [...$token, 'Idempotency-Key' => 'take-'.$this->unknownId()->value]);

        foreach (['a stranger' => $take($stranger), 'an adult of the household' => $take($adult)] as $who => $refused) {
            $this->answered($refused, 422, $who);
            $this->assertSame(['unknownReference', ResolveInputIds::unknown('attendeeIds.0')->message], [$refused->json('error.code'), $refused->json('error.message')], $who);
        }
        $other = $this->openClass(seats: 5);
        $seat = $this->registrations->byAdmin($other, $payer, $this->people->withSignIn());
        $managing = $this->exchanged($this->secretIn((string) $this->app->make(RegistrationLinks::class)->manageLink($seat), RegistrationLinks::MANAGE_PATH));
        $byManageLink = $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/registrations', ['sessionId' => $this->openClass(seats: 5)->public_id, 'attendeeIds' => [$adult->public_id]], [...$managing, 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
        $this->assertNotSame(201, $byManageLink->getStatusCode(), 'The link that manages a registration registers nobody.');
        $this->assertSame(0, $this->stored(Registration::class)->where('person_id', $adult->id)->count(), 'Nobody of the household is seated.');
    }

    public function test_the_others_are_read_in_the_same_statements_however_many_are_listed(): void
    {
        ['household' => $household, 'payer' => $payer] = $this->family();
        $sessions = [
            'a class for anyone' => $this->openClass(seats: 9, lines: [['fromAge' => 0, 'line' => AgeLine::WithGuardian], ['fromAge' => 18, 'line' => AgeLine::Alone]]),
            'an event for members' => $this->openClass(seats: 9, lines: [['fromAge' => 0, 'line' => AgeLine::Alone]], audience: ProgramAudience::Members),
            'a class that requires a certification' => $this->requiringClass(),
        ];
        $as = $this->signedIn(person: $payer)[1];

        $few = array_map(fn (Session $session): int => $this->othersStatements($session, $as, 2), $sessions);
        foreach ([$this->people->person(41), $this->people->person(37), $this->people->person(12)] as $more) {
            $this->assertTrue($this->app->make(HouseholdRepository::class)->add($household, $more));
        }
        $many = array_map(fn (Session $session): int => $this->othersStatements($session, $as, 5), $sessions);

        $this->assertSame($few, $many, 'Two others and five cost the same statements, at each.');
    }

    /**
     * How many statements one read of a session makes for a caller, after the same read once before, so
     * that what a first read keeps is not counted; with how many others it names.
     *
     * @param  Session  $session  The session.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  int  $others  How many others the read names.
     */
    private function othersStatements(Session $session, array $as, int $others): int
    {
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $read = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200);
            $count = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertCount($others, (array) $read->json('yours.others'));

        return $count;
    }

    /**
     * That what another person is answered about someone who cannot register says nothing of why.
     *
     * @param  string  $answer  The answer, as text.
     * @param  string  $what  Which answer.
     */
    private function assertSaysNotWhy(string $answer, string $what): void
    {
        foreach (['suspen', 'status', 'MEM-10', 'Sample private reason'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $answer, $what.' says nothing of why.');
        }
    }

    /**
     * A block from registering that holds now for a person, ending five days from now.
     *
     * @param  Person  $person  The person.
     */
    private function blockOf(Person $person): RegistrationBlock
    {
        $registration = $this->registrations->registered($this->openClass(seats: 5, nonmember: 0, member: 0), $person)->registrations[0];
        $now = CarbonImmutable::now()->startOfSecond();
        $values = ['person_id' => $person->id, 'registration_id' => $registration->id, 'state' => RegistrationBlockState::Approved, 'decided_by_person_id' => $this->people->withSignIn()->id,
            'decided_at' => $now, 'days' => 5, 'starts_at' => $now->subHour(), 'ends_at' => $now->addDays(5)];

        return DB::transaction(static function () use ($values): RegistrationBlock {
            $block = new RegistrationBlock($values);
            $block->save();

            return $block;
        });
    }

    /**
     * A household with saved methods: its payer, a member, guardian of the young person; another adult,
     * not a member; and the young person.
     *
     * @return array{household: Household, payer: Person, adult: Person, minor: Person}
     */
    private function family(): array
    {
        $family = $this->people->household();
        $this->fixture->inGoodStanding(holder: $family['payer']);
        $this->signAgreement($family['payer']);
        foreach (['payer', 'adult'] as $one) {
            $this->savedFake($family[$one], $this->plugin, 'succeeded');
        }

        return $family;
    }

    /**
     * Register the person a path names and some others, as a caller signed in, with the amount the price
     * quote gives for everyone the call seats, unless the body names one.
     *
     * @param  Person  $caller  Who registers and pays.
     * @param  Person  $person  The person the path names.
     * @param  Session  $session  The session.
     * @param  list<Person>  $others  The others named.
     * @param  array<string, mixed>  $more  More of the body.
     * @return TestResponse<Response>
     */
    private function registerFor(Person $caller, Person $person, Session $session, array $others, array $more = []): TestResponse
    {
        $ids = array_map(static fn (Person $one): string => $one->public_id, $others);
        $body = ['sessionId' => $session->public_id, ...($ids === [] ? [] : ['attendeeIds' => $ids]), ...(array_key_exists('expectedTotal', $more) ? [] : ['expectedTotal' => $this->quoted($caller, [$person, ...$others], $session)]), ...$more];

        return $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/registrations', $body, [...$this->signedIn(person: $caller)[1], 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
    }

    /**
     * Cancel a registration as a person signed in.
     *
     * @param  Registration  $registration  The registration.
     * @param  Person  $by  Who cancels.
     * @return TestResponse<Response>
     */
    private function cancelAs(Registration $registration, Person $by): TestResponse
    {
        $as = $this->signedIn(person: $by)[1];
        $read = $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $as);
        $tag = $read->getStatusCode() === 200 ? (string) $read->json('etag') : 'none';

        return $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', [], [...$as, 'Idempotency-Key' => 'cancel-'.$this->unknownId()->value, 'If-Match' => $tag]);
    }

    /**
     * What the price quote totals for some people's seats, paid by one caller, their credit taken off.
     *
     * @param  Person  $payer  Who pays.
     * @param  list<Person>  $people  Whose seats.
     * @param  Session  $session  The session.
     * @return array{amount: int, currency: string}
     */
    private function quoted(Person $payer, array $people, Session $session): array
    {
        $items = [];
        foreach ($people as $person) {
            $items[] = ['type' => 'classSeat', 'thingId' => $session->public_id, 'personId' => $person->public_id];
        }
        $answer = $this->callOperationFromRead('POST', '/api/v1/quotePrice', ['items' => $items], $this->signedIn(person: $payer)[1])->assertStatus(200);
        $total = (int) $answer->json('total.amount');

        return ['amount' => max(0, $total - $this->app->make(LedgerReader::class)->creditApplied($payer, $total)), 'currency' => self::CURRENCY];
    }
}
