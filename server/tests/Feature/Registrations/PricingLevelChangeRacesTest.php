<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Pricing\PriceQuotes;
use App\Models\People\Person;
use App\Models\Registrations\PricingLevelChangeCharge;
use App\Models\Registrations\Registration;
use App\Models\Sessions\PricingLevel;
use App\Services\Pricing\PricingQuotes;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Pricing\ReleasesProcessesTogether;
use Tests\Support\Registrations\ConcurrentPricingLevelChange;

/**
 * Changes of pricing level sent together (docs/design.md EVT-44, EVT-43): each change runs in a process of
 * its own, released together from a gate, so they truly meet. Of two registrations changing to the last seat
 * of a level at once, the lock on the session's row lets one take it and the other is refused that the level
 * is sold out, and the level holds no more than its number, whether the difference is paid later or charged
 * to the saved method at once.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class PricingLevelChangeRacesTest extends WalkInsTestCase
{
    use ReleasesProcessesTogether;

    public function test_two_registrations_changing_to_the_last_seat_of_a_level_at_once_one_takes_it_and_the_other_is_refused(): void
    {
        $this->swap(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        $session = $this->leveledSession([['Regular', 3000, 3000, 500], ['Twin', 3000, 3000, 500, 1]]);
        $ids = $this->levelIds($session);
        $registrations = [];
        foreach ([$this->member(), $this->member()] as $member) {
            $this->registerWith($member, $session, null, ['pricingLevelIds' => [$ids['Regular']]])->assertStatus(201);
            $registrations[] = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->sole();
        }
        $this->work();
        $gate = 'test.gate:levelChange-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, array_map(fn (Registration $registration): string => ConcurrentPricingLevelChange::command($registration->public_id, $ids['Twin'], self::CURRENCY, $gate), $registrations));

        $sorted = $responses;
        sort($sorted);
        $this->assertSame(['changed', 'pricingLevelSoldOut'], $sorted);
        $twin = $this->stored(PricingLevel::class)->where('public_id', $ids['Twin'])->sole();
        $this->assertSame(1, $this->stored(Registration::class)->where('session_id', $session->id)->where('pricing_level_id', $twin->id)->count(), 'The level holds no more than its number.');
    }

    public function test_two_people_paying_for_the_last_seat_of_a_level_with_their_saved_methods_at_once_one_is_charged_and_the_other_is_refused(): void
    {
        $this->swap(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        $session = $this->leveledSession([['Regular', 3000, 3000, 500], ['Kit', 3000, 3000, 900, 1]]);
        $ids = $this->levelIds($session);
        $this->byHand($this->programOf($session), ['pricing_level_change_hours_before' => 24]);
        $registrations = [];
        foreach ([$this->member(), $this->member()] as $member) {
            $this->registerWith($member, $session, null, ['pricingLevelIds' => [$ids['Regular']]])->assertStatus(201);
            $registrations[] = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->sole();
        }
        $this->work();
        $shown = $this->callOperation('GET', '/api/v1/registrations/'.$registrations[0]->public_id, headers: $this->signedIn(person: $this->stored(Person::class)->whereKey($registrations[0]->person_id)->sole())[1])->json('pricingLevelChanges.0.amountDue.amount');
        $gate = 'test.gate:levelCharge-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, array_map(fn (Registration $registration): string => ConcurrentPricingLevelChange::command($registration->public_id, $ids['Kit'], self::CURRENCY, $gate, (int) $shown, $this->folders->root), $registrations));

        $sorted = $responses;
        sort($sorted);
        $this->assertSame(['charged', 'pricingLevelSoldOut'], $sorted);
        $this->assertSame(1, $this->stored(PricingLevelChangeCharge::class)->where('session_id', $session->id)->count(), 'One charge holds the last seat.');
    }
}
