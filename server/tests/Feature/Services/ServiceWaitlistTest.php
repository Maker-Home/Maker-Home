<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\Services\Service;
use App\Models\Services\ServiceHolding;
use App\Models\Services\ServiceUnit;
use App\Models\Services\ServiceWaitlistEntry;
use App\Services\Services\ServiceUnits;
use App\Services\Services\ServiceWaitlistNotices;
use App\Support\Refusal;
use App\Support\Services\ServiceTake;
use App\Support\Services\ServiceWaitlistSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * The waitlist of an extra service (docs/design.md SVC-10): a unit that frees is offered to the first entry
 * whose person is in good standing, for that entry alone, and is free to nobody else meanwhile; an offer
 * taken ends the entry as accepted; one that runs out is counted, told and passed on, and its entry keeps
 * its place and is refused `offerRanOut`; leaving with an offer passes it on at once; a merge keeps the
 * earlier entry; and every path that takes or frees a unit locks the service first.
 */
final class ServiceWaitlistTest extends ServiceWaitlistsTestCase
{
    /** @var list<string> The statements that took a row's lock, in the order they ran. */
    private array $locksTaken = [];

    public function test_a_unit_added_is_offered_to_the_first_in_good_standing_and_is_free_to_nobody_else(): void
    {
        $service = $this->fullService();
        $lapsedMembership = $this->fixture->lapsed();
        $lapsed = $this->stored(Person::class)->whereKey($lapsedMembership->person_id)->sole();
        $first = $this->member();
        $second = $this->member();
        $stranger = $this->member();
        $early = $this->joined($service, $first);
        $passedOver = $this->joinedWhileGood($service, $lapsed);
        $late = $this->joined($service, $second);

        $this->services->unit($service);

        $this->assertNotNull($this->fresh($early)->offer_expires_at);
        $this->assertNull($this->fresh($passedOver)->offer_expires_at, 'A person not in good standing is passed over.');
        $this->assertNull($this->fresh($late)->offer_expires_at);
        $this->assertSame(1, $this->offeredHooks($early));
        $this->assertSame([ServiceWaitlistNotices::OFFERED], $this->noticesOf($early));
        $this->assertSame(0, $this->callOperation('GET', '/api/v1/services/'.$service->public_id)->json('freeUnits'), 'The unit offered is free to nobody else.');
        $this->assertSame(3, $this->callOperation('GET', '/api/v1/services/'.$service->public_id)->json('waitlistLength'));
        $refused = $this->writer()->take(new ServiceTake($stranger, $this->yearly($service), $stranger));
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::NoUnitFree, $refused->code);
        $refusedToo = $this->writer()->take(new ServiceTake($second, $this->yearly($service), $second));
        $this->assertInstanceOf(Refusal::class, $refusedToo);
        $this->assertSame(RefusalCode::NoUnitFree, $refusedToo->code, 'A person waiting further down is not offered it.');

        $taken = $this->holdings->taken($first, $this->yearly($service));

        $entry = $this->fresh($early);
        $this->assertSame('accepted', $entry->ended_as?->value);
        $this->assertSame($taken->holding->id, $entry->service_holding_id);
        $this->assertNull($entry->offer_expires_at);
        $this->assertSame(2, $this->callOperation('GET', '/api/v1/services/'.$service->public_id)->json('waitlistLength'));
    }

    public function test_an_offer_that_runs_out_is_counted_told_and_passed_on_and_its_entry_keeps_its_place(): void
    {
        $service = $this->fullService();
        $first = $this->member();
        $second = $this->member();
        $early = $this->joined($service, $first);
        $late = $this->joined($service, $second);
        $this->services->unit($service);
        $until = $this->fresh($early)->offer_expires_at;
        $this->assertNotNull($until);

        $this->travelTo(CarbonImmutable::instance($until)->subSecond());
        $this->runJob();
        $this->assertSame(0, $this->fresh($early)->offers_missed, 'An offer still live is left alone.');
        $this->travelTo(CarbonImmutable::instance($until)->addSecond());
        $this->runJob();
        $this->runJob();

        $missed = $this->fresh($early);
        $this->assertNull($missed->ended_at);
        $this->assertNull($missed->offer_expires_at);
        $this->assertSame(1, $missed->offers_missed);
        $this->assertSame([ServiceWaitlistNotices::OFFERED, ServiceWaitlistNotices::PASSED], $this->noticesOf($early));
        $this->assertNotNull($this->fresh($late)->offer_expires_at, 'The unit passes to the next person waiting.');
        $this->assertSame(1, $this->offeredHooks($late));
        $refused = $this->writer()->take(new ServiceTake($first, $this->yearly($service), $first));
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::OfferRanOut, $refused->code);
        [, $as] = $this->signedIn(person: $first);
        $this->callOperation('GET', '/api/v1/serviceWaitlistEntries/'.$early->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('state', 'waiting')->assertJsonPath('position', 1)->assertJsonPath('offerExpiresAt', null);
    }

    public function test_leaving_with_an_offer_declines_it_and_passes_it_on_at_once(): void
    {
        $service = $this->fullService();
        $first = $this->member();
        $second = $this->member();
        $early = $this->joined($service, $first);
        $late = $this->joined($service, $second);
        $this->services->unit($service);

        $left = DB::transaction(fn (): ServiceWaitlistEntry => $this->waitlists()->leave($early, $first));

        $this->assertSame('left', $left->ended_as?->value);
        $this->assertSame($first->id, $left->ended_by_person_id);
        $this->assertSame(0, $this->fresh($early)->offers_missed, 'Saying no is no missed offer.');
        $this->assertNotNull($this->fresh($late)->offer_expires_at);
        $this->assertSame(DB::transaction(fn (): ServiceWaitlistEntry => $this->waitlists()->leave($early, $first))->ended_at?->format('U.u'), $left->ended_at?->format('U.u'), 'Leaving again answers it as it stands.');
    }

    public function test_a_unit_found_empty_is_offered_and_the_offered_person_takes_it(): void
    {
        $service = $this->services->service();
        $unit = $this->services->unit($service);
        $this->holdings->brought($this->people->person(), $this->yearly($service), $unit, -20);
        $member = $this->member();
        $entry = $this->joined($service, $member);

        $released = DB::transaction(fn (): object => $this->writer()->confirmEmpty($unit, null));

        $this->assertNotInstanceOf(Refusal::class, $released);
        $this->assertNotNull($this->fresh($entry)->offer_expires_at);
        $taken = $this->holdings->taken($member, $this->yearly($service));
        $this->assertSame($unit->id, $taken->holding->service_unit_id);
        $this->assertSame('accepted', $this->fresh($entry)->ended_as?->value);
    }

    public function test_a_take_whose_charge_fails_still_ends_the_entry_and_its_unit_is_offered_on_by_the_job(): void
    {
        $service = $this->fullService();
        $failing = $this->member('neverWorks');
        $next = $this->member();
        $early = $this->joined($service, $failing);
        $late = $this->joined($service, $next);
        $this->services->unit($service);

        $this->holdings->taken($failing, $this->yearly($service));
        $this->work();
        $this->assertSame('accepted', $this->fresh($early)->ended_as?->value, 'Taking ends the entry whether or not the charge succeeds.');
        $this->assertNull($this->fresh($late)->offer_expires_at);

        $this->runJob();

        $this->assertNotNull($this->fresh($late)->offer_expires_at);
    }

    public function test_joining_is_refused_while_a_unit_is_free_and_for_a_service_with_no_units(): void
    {
        $member = $this->member();
        $open = $this->services->service();
        $this->services->unit($open);
        $plain = $this->services->service(numbered: false);
        $lapsedMembership = $this->fixture->lapsed();
        $lapsed = $this->stored(Person::class)->whereKey($lapsedMembership->person_id)->sole();
        $full = $this->fullService();

        $this->assertRefused(RefusalCode::ServiceNotFull, $this->waitlists()->join($open, $member));
        $this->assertRefused(RefusalCode::ServiceNotNumbered, $this->waitlists()->join($plain, $member));
        $this->assertRefused(RefusalCode::NotInGoodStanding, $this->waitlists()->join($full, $lapsed));
        $entry = $this->joined($full, $member);
        $this->assertSame($entry->id, $this->joined($full, $member)->id, 'An entry that stands is answered as it is.');
        $this->assertSame(1, $this->stored(ServiceWaitlistEntry::class)->where('person_id', $member->id)->count());
    }

    public function test_a_merge_keeps_the_earlier_entry_and_moves_the_person(): void
    {
        $service = $this->fullService();
        $kept = $this->member();
        $merged = $this->member();
        $first = $this->joined($service, $merged);
        $second = $this->joined($service, $kept);

        $this->assertInstanceOf(Person::class, DB::transaction(fn (): object => $this->app->make(PersonMerger::class)->merge($kept, $merged, $kept)));

        $this->assertNull($this->fresh($first)->ended_at, 'The earlier of the two stands, whoever held it.');
        $this->assertSame($kept->id, $this->fresh($first)->person_id);
        $this->assertSame('left', $this->fresh($second)->ended_as?->value);
        $this->assertSame($kept->id, $this->fresh($second)->person_id);
    }

    public function test_every_path_that_takes_or_frees_a_unit_locks_the_service_first(): void
    {
        $service = $this->services->service();
        $unit = $this->services->unit($service);
        $this->holdings->brought($this->people->person(), $this->yearly($service), $unit, -20);
        $member = $this->member();
        $other = $this->member();

        $paths = [
            'join' => fn (): object => $this->waitlists()->join($service, $member),
            'confirm empty' => fn (): object => $this->writer()->confirmEmpty($unit, null),
            'take' => fn (): object => $this->writer()->take(new ServiceTake($member, $this->yearly($service), $member)),
            'join again' => fn (): object => $this->waitlists()->join($service, $other),
            'add a unit' => fn (): object => $this->app->make(ServiceUnits::class)->add($service, 'A'.bin2hex(random_bytes(3)), 'The rack'),
            'leave' => fn (): object => $this->waitlists()->leave($this->stored(ServiceWaitlistEntry::class)->where('person_id', $other->id)->sole(), $other),
            'job' => fn (): int => $this->waitlists()->runAll(),
        ];
        DB::listen(function (QueryExecuted $query): void {
            if (str_contains(strtolower($query->sql), 'for update')) {
                $this->locksTaken[] = strtolower($query->sql);
            }
        });
        foreach ($paths as $name => $path) {
            $this->locksTaken = [];
            $answer = DB::transaction($path);
            $this->assertNotInstanceOf(Refusal::class, $answer, $name);
            $taken = $this->takenLocks();
            $this->assertNotSame([], $taken, "The path {$name} takes a lock.");
            $this->assertStringContainsString('from "services"', $taken[0] ?? '', "The path {$name} locks the service first.");
        }
        $this->assertSame(1, $this->stored(ServiceHolding::class)->where('holder_person_id', $member->id)->count());
        $this->assertSame(2, $this->stored(ServiceUnit::class)->where('service_id', $service->id)->count());
    }

    public function test_the_length_of_an_offer_is_a_setting(): void
    {
        $this->settings->set(ServiceWaitlistSettings::OFFER_SECONDS, 3600);
        $service = $this->fullService();
        $entry = $this->joined($service, $this->member());

        $this->services->unit($service);

        $this->assertSame(CarbonImmutable::now()->addHour()->getTimestamp(), $this->fresh($entry)->offer_expires_at?->getTimestamp());
        $this->assertSame(259_200, ServiceWaitlistSettings::DEFAULT_OFFER_SECONDS, 'Three days at first.');
    }

    /**
     * The statements that took a row's lock since the list was last emptied.
     *
     * @return list<string>
     */
    private function takenLocks(): array
    {
        return $this->locksTaken;
    }

    /**
     * A person who was in good standing when they joined, and is not now.
     *
     * @param  Service  $service  The service.
     * @param  Person  $person  The person, not in good standing now.
     */
    private function joinedWhileGood(Service $service, Person $person): ServiceWaitlistEntry
    {
        $entry = new ServiceWaitlistEntry(['service_id' => $service->id, 'person_id' => $person->id, 'offer_expires_at' => null, 'offers_missed' => 0, 'ended_at' => null, 'ended_as' => null, 'ended_by_person_id' => null, 'service_holding_id' => null]);
        DB::transaction(static fn (): bool => $entry->save());

        return $entry;
    }

    /**
     * That an answer is a refusal with a code.
     *
     * @param  RefusalCode  $code  The code.
     * @param  object  $answer  The answer.
     */
    private function assertRefused(RefusalCode $code, object $answer): void
    {
        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame($code, $answer->code);
    }
}
