<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Registrations\Registration;
use App\Services\Ledger\LedgerReader;
use App\Services\Registrations\RegistrationLinks;
use App\Services\Sessions\SessionRepository;
use App\Support\Sessions\SessionTermsSettings;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * A cancel of a registration that others of the person's are linked to (docs/design.md CERT-5, EVT-7):
 * refused `cancelsLinked`, naming them with how each is linked, with nothing canceled; sent again with
 * `cancelLinked`, it and each linked one, down a chain and up to the earlier seats nothing else needs, are
 * canceled in one transaction, each given back by its own session's terms. A payment still going through on
 * a linked one refuses the whole cancel. One nothing is linked to is canceled as before. An admin and a
 * key are refused and agree the same way, and each linked one is canceled as an admin's cancel, naming
 * them. The answer names each registration canceled with what was given back for each. The link that
 * manages one registration cancels it alone, so it is refused where any is linked. A later seat held
 * unpaid is canceled with the chain, and a guardian cancels a child's chain. An earlier session begun is
 * never canceled with a later one. The set is worked out again once the linked rows are locked: a sibling
 * registered meanwhile keeps the earlier seat, and one that joins the set refuses the cancel anew. A repeat with the same key replays, another key gives nothing twice,
 * and a stale tag writes nothing.
 */
final class CancelLinkedRegistrationsTest extends OnItsWayTestCase
{
    public function test_a_cancel_of_the_earlier_is_refused_naming_the_later_and_cancels_nothing(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3);
        $later = $this->classOf($this->program(requires: $safety), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $seat = $this->registrations->registered($earlier, $member)->registrations[0];
        $this->register($member, $later, $as)->assertStatus(201);
        $resting = $this->registrationOf($later, $member);

        $title = $this->app->make(SessionRepository::class)->rulesOf($later)->title;
        $this->cancel($seat, $as)->assertStatus(409)->assertJsonPath('error.code', 'cancelsLinked')
            ->assertJsonPath('error.message', 'Your registration for '.$title.' on '.$this->at(10)->format('l, F j').' is linked to this one and would be canceled with it. Confirm to cancel both.')
            ->assertJsonPath('error.linked', [['id' => $resting->public_id, 'sessionId' => $later->public_id, 'sessionTitle' => $title, 'startsOn' => $this->at(10)->format('Y-m-d'), 'link' => 'restsOnThis']]);

        $this->assertSame(0, $this->stored(Registration::class)->where('person_id', $member->id)->whereNotNull('canceled_at')->count(), 'Nothing is canceled.');
    }

    public function test_with_cancel_linked_a_chain_of_three_is_canceled_together_each_given_back_by_its_own_terms(): void
    {
        $this->settings->set(SessionTermsSettings::CANCEL_HOURS_BEFORE, 24);
        $this->settings->set(SessionTermsSettings::CANCELLATION_FEE_PERCENT, 60);
        $first = $this->program(2500);
        $one = $this->grants($first);
        $second = $this->program(2000, $one);
        $two = $this->grants($second);
        $firstSession = $this->classOf($first, 3);
        // The later sessiones take a deadline a month before they start, so a cancel now is past it.
        $this->settings->set(SessionTermsSettings::CANCEL_HOURS_BEFORE, 24 * 30);
        $secondSession = $this->classOf($second, 10);
        $this->settings->set(SessionTermsSettings::CANCELLATION_FEE_PERCENT, 100);
        $thirdSession = $this->classOf($this->program(1500, $two), 17);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        foreach ([$firstSession, $secondSession, $thirdSession] as $session) {
            $this->register($member, $session, $as)->assertStatus(201);
            $this->work();
        }
        $seat = $this->registrationOf($firstSession, $member);

        $this->cancel($seat, $as)->assertStatus(409)->assertJsonPath('error.code', 'cancelsLinked')->assertJsonCount(2, 'error.linked');
        $this->cancel($seat, $as, ['cancelLinked' => true])->assertStatus(200)->assertJsonPath('registration.state', 'canceled')->assertJsonPath('givenBack.amount', 2500)
            ->assertJsonCount(3, 'canceled')
            ->assertJsonPath('canceled.0.registrationId', $seat->public_id)->assertJsonPath('canceled.0.givenBack.amount', 2500)
            ->assertJsonPath('canceled.1.registrationId', $this->registrationOf($secondSession, $member)->public_id)->assertJsonPath('canceled.1.givenBack.amount', 800)
            ->assertJsonPath('canceled.2.registrationId', $this->registrationOf($thirdSession, $member)->public_id)->assertJsonPath('canceled.2.givenBack', null);

        foreach ([$firstSession, $secondSession, $thirdSession] as $session) {
            $this->assertNotNull($this->registrationOf($session, $member)->canceled_at, $session->public_id);
        }
        $amounts = array_map(static fn (mixed $amount): int => (int) $amount, $this->stored(RefundOrder::class)->where('person_id', $member->id)->orderBy('amount')->pluck('amount')->all());
        $this->assertSame([800, 2500], $amounts, 'The first gives back all, the second its forty percent, the third nothing.');
    }

    public function test_a_payment_going_through_on_a_later_registration_refuses_the_whole_cancel(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3);
        $later = $this->classOf($this->program(2500, $safety), 10);
        $member = $this->member('pending');
        [, $as] = $this->signedIn(person: $member);
        $seat = $this->registrations->registered($earlier, $member)->registrations[0];
        $this->register($member, $later, $as)->assertStatus(201);

        $this->cancel($seat, $as, ['cancelLinked' => true])->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay');

        $this->assertSame(0, $this->stored(Registration::class)->where('person_id', $member->id)->whereNotNull('canceled_at')->count(), 'Nothing is canceled.');
    }

    public function test_a_registration_nothing_is_linked_to_is_canceled_as_before(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $alone = $this->registrations->registered($this->classOf($this->program(), 4), $member)->registrations[0];

        $this->cancel($alone, $as)->assertStatus(200)->assertJsonPath('registration.state', 'canceled')->assertJsonCount(1, 'canceled');
    }

    public function test_a_cancel_of_the_later_is_refused_naming_the_earlier_and_cancels_both_each_by_its_own_terms(): void
    {
        $this->settings->set(SessionTermsSettings::CANCEL_HOURS_BEFORE, 24);
        $first = $this->program(1000);
        $safety = $this->grants($first);
        $earlier = $this->classOf($first, 3);
        // The later session takes a deadline a month before it starts, so a cancel now is past it.
        $this->settings->set(SessionTermsSettings::CANCEL_HOURS_BEFORE, 24 * 30);
        $this->settings->set(SessionTermsSettings::CANCELLATION_FEE_PERCENT, 60);
        $later = $this->classOf($this->program(2000, $safety), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        foreach ([$earlier, $later] as $session) {
            $this->register($member, $session, $as)->assertStatus(201);
            $this->work();
        }
        $seat = $this->registrationOf($earlier, $member);
        $resting = $this->registrationOf($later, $member);
        $title = $this->app->make(SessionRepository::class)->rulesOf($earlier)->title;

        $this->cancel($resting, $as)->assertStatus(409)->assertJsonPath('error.code', 'cancelsLinked')
            ->assertJsonPath('error.message', 'Your seat in '.$title.' on '.$this->at(3)->format('l, F j').', which this class needs, would be canceled with it. Confirm to cancel both.')
            ->assertJsonPath('error.linked', [['id' => $seat->public_id, 'sessionId' => $earlier->public_id, 'sessionTitle' => $title, 'startsOn' => $this->at(3)->format('Y-m-d'), 'link' => 'thisRestsOn']]);
        $this->assertSame(0, $this->stored(Registration::class)->where('person_id', $member->id)->whereNotNull('canceled_at')->count(), 'Nothing is canceled.');

        $this->cancel($resting, $as, ['cancelLinked' => true])->assertStatus(200)
            ->assertJsonPath('givenBack.amount', 800)
            ->assertJsonPath('canceled.0.registrationId', $resting->public_id)->assertJsonPath('canceled.0.givenBack.amount', 800)
            ->assertJsonPath('canceled.1.registrationId', $seat->public_id)->assertJsonPath('canceled.1.givenBack.amount', 1000);

        $seat->refresh();
        $resting->refresh();
        $this->assertSame(['Canceled with the later class that needed it.', 'Canceled at the request of the person registered.'], [$seat->cancel_reason, $resting->cancel_reason]);
        $this->assertSame([$member->id, $member->id], [$seat->canceled_by_person_id, $resting->canceled_by_person_id], 'Each names who canceled it.');
    }

    public function test_an_earlier_seat_a_sibling_still_needs_stays_and_goes_with_the_siblings_cancel(): void
    {
        $first = $this->program();
        $safety = $this->grants($first);
        $earlier = $this->classOf($first, 3);
        $one = $this->classOf($this->program(requires: $safety), 10);
        $other = $this->classOf($this->program(requires: $safety), 12);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $seat = $this->registrations->registered($earlier, $member)->registrations[0];
        $this->register($member, $one, $as)->assertStatus(201);
        $this->register($member, $other, $as)->assertStatus(201);

        $this->cancel($this->registrationOf($one, $member), $as)->assertStatus(200)->assertJsonCount(1, 'canceled');
        $this->assertNull($seat->refresh()->canceled_at, 'The other class still needs it.');

        $this->cancel($this->registrationOf($other, $member), $as)->assertStatus(409)->assertJsonPath('error.linked.0.id', $seat->public_id);
        $this->cancel($this->registrationOf($other, $member), $as, ['cancelLinked' => true])->assertStatus(200)->assertJsonCount(2, 'canceled');
        $this->assertNotNull($seat->refresh()->canceled_at);
    }

    public function test_a_chain_of_three_canceled_from_the_middle_takes_the_one_above_and_the_one_below(): void
    {
        $first = $this->program();
        $one = $this->grants($first);
        $second = $this->program(0, $one);
        $two = $this->grants($second);
        $firstSession = $this->classOf($first, 3);
        $secondSession = $this->classOf($second, 10);
        $thirdSession = $this->classOf($this->program(0, $two), 17);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        foreach ([$firstSession, $secondSession, $thirdSession] as $session) {
            $this->register($member, $session, $as)->assertStatus(201);
        }
        $middle = $this->registrationOf($secondSession, $member);

        $this->cancel($middle, $as)->assertStatus(409)
            ->assertJsonPath('error.linked.0.id', $this->registrationOf($firstSession, $member)->public_id)->assertJsonPath('error.linked.0.link', 'thisRestsOn')
            ->assertJsonPath('error.linked.1.id', $this->registrationOf($thirdSession, $member)->public_id)->assertJsonPath('error.linked.1.link', 'restsOnThis');
        $this->cancel($middle, $as, ['cancelLinked' => true])->assertStatus(200)->assertJsonCount(3, 'canceled');

        foreach ([$firstSession, $secondSession, $thirdSession] as $session) {
            $this->assertNotNull($this->registrationOf($session, $member)->canceled_at, $session->public_id);
        }
    }

    public function test_an_earlier_class_that_has_started_is_never_canceled_with_the_later_one(): void
    {
        $first = $this->program();
        $safety = $this->grants($first);
        $earlier = $this->classOf($first, 1);
        $later = $this->classOf($this->program(requires: $safety), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $seat = $this->registrations->registered($earlier, $member)->registrations[0];
        $this->register($member, $later, $as)->assertStatus(201);
        $this->travelTo($this->at(1)->modify('+30 minutes'));

        $this->cancel($this->registrationOf($later, $member), $as)->assertStatus(200)->assertJsonCount(1, 'canceled');

        $this->assertNull($seat->refresh()->canceled_at, 'A class begun is not undone.');
    }

    public function test_an_admin_and_a_key_are_refused_naming_every_linked_one_and_cancel_each_as_an_admins_cancel(): void
    {
        $first = $this->program(1000);
        $safety = $this->grants($first);
        $earlier = $this->classOf($first, 3);
        $later = $this->classOf($this->program(2000, $safety), 10);
        foreach (['admin', 'key'] as $who) {
            $member = $this->member();
            [, $as] = $this->signedIn(person: $member);
            foreach ([$earlier, $later] as $session) {
                $this->register($member, $session, $as)->assertStatus(201);
                $this->work();
            }
            $seat = $this->registrationOf($earlier, $member);
            $resting = $this->registrationOf($later, $member);
            $permissions = [Permission::EventsRegistrationCancel, Permission::MembersPersonView, Permission::MembersPersonPhotoView];
            if ($who === 'admin') {
                $admin = $this->people->withSignIn();
                [, $headers] = $this->signedIn($permissions, person: $admin);
            } else {
                $made = KeysAlone::make($this->app, $this->people, $permissions);
                $headers = KeysAlone::headers($made);
            }

            $this->cancel($seat, $headers)->assertStatus(409)->assertJsonPath('error.code', 'cancelsLinked')
                ->assertJsonPath('error.message', fn (string $words): bool => str_starts_with($words, 'Their registration for '))
                ->assertJsonPath('error.linked.0.id', $resting->public_id);
            $this->cancel($seat, $headers, ['reason' => 'Asked by phone.', 'cancelLinked' => true])->assertStatus(200)
                ->assertJsonCount(2, 'canceled');

            $seat->refresh();
            $resting->refresh();
            $this->assertSame(['Asked by phone.', 'Canceled with the earlier class it needed.'], [$seat->cancel_reason, $resting->cancel_reason], $who);
            $by = $who === 'admin' ? [$admin->id, null] : [null, $made->key->id];
            foreach ([$seat, $resting] as $one) {
                $this->assertSame($by, [$one->canceled_by_person_id, $one->canceled_by_integration_key_id], $who.' is named on each cancel.');
            }
            $this->assertSame(0, $this->app->make(LedgerReader::class)->balance($member)->inCredit->amount, 'An admin\'s cancel holds nothing as credit.');
            $amounts = array_map(static fn (mixed $amount): int => (int) $amount, $this->stored(RefundOrder::class)->where('person_id', $member->id)->orderBy('amount')->pluck('amount')->all());
            $this->assertSame([1000, 2000], $amounts, 'Each is refunded to the method that paid it.');
        }
    }

    public function test_a_repeat_replays_another_key_gives_nothing_twice_and_a_stale_tag_writes_nothing(): void
    {
        $first = $this->program(1000);
        $safety = $this->grants($first);
        $earlier = $this->classOf($first, 3);
        $later = $this->classOf($this->program(2000, $safety), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        foreach ([$earlier, $later] as $session) {
            $this->register($member, $session, $as)->assertStatus(201);
            $this->work();
        }
        $seat = $this->registrationOf($earlier, $member);
        $path = '/api/v1/registrations/'.$seat->public_id.'/cancel';

        $this->callOperation('POST', $path, ['cancelLinked' => true], [...$as, 'If-Match' => '"r00000000000000000000000000000000"', 'Idempotency-Key' => 'stale-'.$this->unknownId()->value])->assertStatus(412);
        $this->assertSame(0, $this->stored(Registration::class)->where('person_id', $member->id)->whereNotNull('canceled_at')->count(), 'A stale tag writes nothing.');

        $key = [...$as, 'Idempotency-Key' => 'linked-'.$this->unknownId()->value];
        $once = $this->callOperationFromRead('POST', $path, ['cancelLinked' => true], $key)->assertStatus(200)->assertJsonCount(2, 'canceled');
        $this->assertSame($once->json(), $this->callOperationFromRead('POST', $path, ['cancelLinked' => true], $key)->assertStatus(200)->json(), 'The same key replays the answer.');
        $this->cancel($seat, $as, ['cancelLinked' => true])->assertStatus(200)->assertJsonPath('registration.state', 'canceled');

        $this->assertSame(2, $this->stored(RefundOrder::class)->where('person_id', $member->id)->count(), 'Each is given back once.');
    }

    public function test_the_link_that_manages_one_registration_cancels_it_alone_and_is_refused_where_any_is_linked(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3);
        $later = $this->classOf($this->program(requires: $safety), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        // A link that manages a registration is made for one a purchase or an admin made.
        $seat = $this->registrations->byAdmin($earlier, $member, $this->people->withSignIn());
        $this->register($member, $later, $as)->assertStatus(201);
        $link = (string) $this->app->make(RegistrationLinks::class)->manageLink($seat);
        $token = $this->exchanged($this->secretIn($link, RegistrationLinks::MANAGE_PATH));

        $this->callOperation('GET', '/api/v1/registrations/'.$seat->public_id, headers: $token)->assertStatus(200)->assertJsonPath('linked.0.session.id', $later->public_id);
        foreach ([[], ['cancelLinked' => true]] as $body) {
            $this->cancel($seat, $token, $body)->assertStatus(409)->assertJsonPath('error.code', 'cancelsLinked')->assertJsonPath('error.linked.0.sessionId', $later->public_id);
        }

        $this->assertSame(0, $this->stored(Registration::class)->where('person_id', $member->id)->whereNotNull('canceled_at')->count(), 'Nothing is canceled.');
        $this->cancel($seat, $as, ['cancelLinked' => true])->assertStatus(200)->assertJsonCount(2, 'canceled');
    }

    public function test_cancel_linked_cancels_a_later_registration_held_unpaid_and_a_guardians_cancel_cancels_a_childs_chain(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3);
        $later = $this->classOf($this->program(2500, $safety), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $seat = $this->registrations->registered($earlier, $member)->registrations[0];
        $held = $this->registrations->byAdmin($later, $member, $this->people->withSignIn(), false);
        $this->assertNull($held->confirmed_at, 'The later seat is held, its invoice not paid, and nothing charged.');

        $this->cancel($seat, $as, ['cancelLinked' => true])->assertStatus(200)->assertJsonPath('canceled.1.registrationId', $held->public_id)->assertJsonPath('canceled.1.givenBack', null);
        $this->assertNotNull($this->registrationOf($later, $member)->canceled_at);

        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        [, $asGuardian] = $this->signedIn(person: $guardian);
        $childSeat = $this->registrations->registered($this->classOf($earlierProgram, 4), $child, [], $guardian)->registrations[0];
        $childProgram = $this->program(requires: $safety);
        $childLater = $this->classOf($childProgram, 11);
        $this->registrations->registered($childLater, $child, [], $guardian);

        $this->cancel($childSeat, $asGuardian)->assertStatus(409)->assertJsonPath('error.code', 'cancelsLinked');
        $this->cancel($childSeat, $asGuardian, ['cancelLinked' => true])->assertStatus(200)->assertJsonPath('registration.state', 'canceled')
            ->assertJsonCount(2, 'canceled')->assertJsonPath('canceled.0.registrationId', $childSeat->public_id)
            ->assertJsonPath('canceled.1.registrationId', $this->registrationOf($childLater, $child)->public_id)->assertJsonPath('canceled.1.sessionTitle', $childProgram->name)
            ->assertJsonMissingPath('canceled.1.givenBack');
        $this->assertNotNull($this->registrationOf($childLater, $child)->canceled_at);
    }

    public function test_a_second_earlier_seat_that_gives_the_same_certification_keeps_the_later_one(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $later = $this->classOf($this->program(requires: $safety), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $seat = $this->registrations->registered($this->classOf($earlierProgram, 3), $member)->registrations[0];
        $this->registrations->registered($this->classOf($earlierProgram, 4), $member);
        $this->register($member, $later, $as)->assertStatus(201);

        $this->cancel($seat, $as)->assertStatus(200)->assertJsonPath('registration.state', 'canceled');

        $this->assertNull($this->registrationOf($later, $member)->canceled_at);
    }

    public function test_the_set_is_worked_out_again_once_the_linked_rows_are_locked(): void
    {
        $first = $this->program();
        $safety = $this->grants($first);
        $earlier = $this->classOf($first, 3);
        $one = $this->classOf($this->program(requires: $safety), 10);
        $sibling = $this->classOf($this->program(requires: $safety), 12);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $seat = $this->registrations->registered($earlier, $member)->registrations[0];
        $this->register($member, $one, $as)->assertStatus(201);
        $resting = $this->registrationOf($one, $member);

        // While the earlier seat's row is being locked, the person registers for a sibling class on its strength.
        $this->meanwhile($seat, fn (): mixed => $this->registrations->registered($sibling, $member));
        $this->cancel($resting, $as, ['cancelLinked' => true])->assertStatus(200)->assertJsonCount(1, 'canceled');
        $this->assertNull($seat->refresh()->canceled_at, 'The sibling registered meanwhile still needs it.');
        $this->assertNull($this->registrationOf($sibling, $member)->canceled_at);

        // A later registration that joins the set while it is locked refuses the cancel, naming the set anew.
        $third = $this->classOf($this->program(requires: $safety), 14);
        $siblingSeat = $this->registrationOf($sibling, $member);
        $this->meanwhile($siblingSeat, fn (): mixed => $this->registrations->registered($third, $member));
        $this->cancel($seat, $as, ['cancelLinked' => true])->assertStatus(409)->assertJsonPath('error.code', 'cancelsLinked')->assertJsonCount(2, 'error.linked');
        $this->assertNull($seat->refresh()->canceled_at, 'Nothing is canceled.');
    }

    /**
     * Do some work once, at the moment a registration's row is taken for update as a linked one, inside the
     * same transaction, as a registration made by another call that commits just before the lock would.
     *
     * @param  Registration  $registration  The registration whose lock it waits for.
     * @param  \Closure(): mixed  $work  The work.
     */
    private function meanwhile(Registration $registration, \Closure $work): void
    {
        $done = false;
        DB::listen(static function (QueryExecuted $query) use ($registration, $work, &$done): void {
            if (! $done && str_contains($query->sql, 'for update') && str_contains($query->sql, '"registrations"."id" in ('.$registration->id.')')) {
                $done = true;
                $work();
            }
        });
    }
}
