<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Sessions\WaitlistMode;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SessionPurchase;
use App\Models\Registrations\SessionPurchaseSeat;
use App\Models\Sessions\Session;
use App\Services\Programs\Programs;
use App\Support\Programs\ProgramChange;
use App\Support\Refusal;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\WaitlistSettings;
use Illuminate\Support\Facades\DB;

/**
 * Waiting for a pricing level (docs/design.md EVT-31, EVT-43, EVT-6): a session limits its seats by its own
 * number or by numbers on its levels, never both, and with numbers on its levels its seats are their sum, or
 * no limit where a level has none. Such a session has a waiting list for each level with a number and none of
 * its own: a person, or a visitor by their address, joins a level's list once that level is sold out, also
 * while another level has seats,
 * their place is their place in that list, a seat that frees in a level is offered to that level's list, and
 * an offered seat is taken at that level. A level with no number has no list. A session limited by its own
 * number keeps its one list, and the level is chosen as the seat is taken.
 */
final class LevelWaitlistTest extends WalkInsTestCase
{
    public function test_an_event_limits_its_seats_by_its_own_number_or_by_its_levels_never_both(): void
    {
        $programs = $this->app->make(Programs::class);
        $levels = $this->leveledSession([['Regular', 2000, 3000, null, 3], ['VIP', 2000, 3000, 2500, 1]]);
        $this->callOperation('GET', '/api/v1/sessions/'.$levels->public_id)->assertStatus(200)->assertJsonPath('seats.limit', 4);

        $both = $programs->change($this->programOf($levels), new ProgramChange(null, null, null, false, null, true, 6, null));

        $this->assertInstanceOf(Refusal::class, $both);
        $this->assertSame(['seats' => 'You can\'t limit the seats both here and on the options. Clear the seats, or each option\'s number.'], $both->fields);
        $ids = $this->levelIds($levels);
        $programs->change($this->programOf($levels), new ProgramChange(null, null, [new PricingLevelInput($ids['Regular'], 'Regular', null, $this->money(2000), $this->money(3000), null, null), new PricingLevelInput($ids['VIP'], 'VIP', null, $this->money(2000), $this->money(3000), $this->money(2500), 1)], false, null, false, null, null));
        $this->callOperation('GET', '/api/v1/sessions/'.$levels->public_id)->assertStatus(200)->assertJsonPath('seats.limit', null);
    }

    public function test_a_person_waits_for_a_level_sold_out_while_another_has_seats_and_is_offered_a_seat_of_it(): void
    {
        $session = $this->leveledSession([['Regular', 2000, 3000, null, 2], ['VIP', 2000, 3000, 2500, 1]]);
        $ids = $this->levelIds($session);
        $holder = $this->member();
        $this->signAgreement($holder);
        $this->registerWith($holder, $session, null, ['pricingLevelIds' => [$ids['VIP']]])->assertStatus(201);
        $held = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $holder->id)->sole();
        [, $first] = $this->signedIn(person: $this->member());
        [, $second] = $this->signedIn(person: $this->member());

        $this->join($session, [], $first)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['pricingLevelId']]]);
        $this->join($session, ['pricingLevelId' => $ids['Regular']], $first)->assertStatus(409)->assertJsonPath('error.code', 'sessionNotFull');
        $place = $this->join($session, ['pricingLevelId' => $ids['VIP']], $first)->assertStatus(201)
            ->assertJsonPath('pricingLevel', ['id' => $ids['VIP'], 'name' => 'VIP'])->assertJsonPath('position', 1);
        $this->join($session, ['pricingLevelId' => $ids['VIP']], $second)->assertStatus(201)->assertJsonPath('position', 2);
        $this->buyWith($session, null, more: ['pricingLevelIds' => [$ids['Regular']]])->assertStatus(201);

        $this->work();
        $this->cancelOne($held);
        $this->offerSeats();

        $id = (string) $place->json('id');
        $this->assertNotNull($this->entry($id)->offer_expires_at, 'The first of the level\'s list is offered its seat.');
        $this->buyWith($session, null, more: ['pricingLevelIds' => [$ids['VIP']]])->assertStatus(409)->assertJsonPath('error.code', 'pricingLevelSoldOut');
        $this->callOperationFromRead('POST', '/api/v1/sessionWaitlistEntries/'.$id.'/purchases', ['pricingLevelIds' => [$ids['Regular']]], [...$first, 'Idempotency-Key' => 'take-'.$this->unknownId()->value])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['pricingLevelIds.0']]]);
        $taken = $this->callOperationFromRead('POST', '/api/v1/sessionWaitlistEntries/'.$id.'/purchases', [], [...$first, 'Idempotency-Key' => 'take-'.$this->unknownId()->value])->assertStatus(201);

        $purchase = $this->purchase((string) $taken->json('purchase.id'));
        $seats = $this->stored(SessionPurchaseSeat::class)->whereIn('session_purchase_id', $this->stored(SessionPurchase::class)->where('purchase_id', $purchase->id)->pluck('id'))->sole();
        $this->assertSame($this->levelKeyOf($session, 'VIP'), $seats->pricing_level_id, 'The offered seat is taken at its level.');
    }

    public function test_a_visitor_waits_for_a_level_sold_out_while_another_has_seats(): void
    {
        $session = $this->leveledSession([['Regular', 2000, 3000, null, 2], ['VIP', 2000, 3000, 2500, 1]]);
        $ids = $this->levelIds($session);
        $holder = $this->member();
        $this->signAgreement($holder);
        $this->registerWith($holder, $session, null, ['pricingLevelIds' => [$ids['VIP']]])->assertStatus(201);

        $this->join($session, [...$this->visitor(), 'pricingLevelId' => $ids['Regular']])->assertStatus(409)->assertJsonPath('error.code', 'sessionNotFull');
        $place = $this->join($session, [...$this->visitor(), 'pricingLevelId' => $ids['VIP']])->assertStatus(201)->assertJsonPath('pricingLevel', ['id' => $ids['VIP'], 'name' => 'VIP']);

        $this->assertSame($this->levelKeyOf($session, 'VIP'), $this->entry((string) $place->json('id'))->pricing_level_id);
    }

    public function test_where_everyone_is_told_a_seat_that_frees_in_a_level_is_told_to_that_levels_list_alone(): void
    {
        $this->settings->set(WaitlistSettings::MODE, WaitlistMode::Everyone->value);
        $session = $this->leveledSession([['Regular', 2000, 3000, null, 1], ['VIP', 2000, 3000, 2500, 1]]);
        $ids = $this->levelIds($session);
        $regular = $this->member();
        $vip = $this->member();
        $this->signAgreement($regular);
        $this->signAgreement($vip);
        $this->registerWith($regular, $session, null, ['pricingLevelIds' => [$ids['Regular']]])->assertStatus(201);
        $this->registerWith($vip, $session, null, ['pricingLevelIds' => [$ids['VIP']]])->assertStatus(201);
        [, $waitsRegular] = $this->signedIn(person: $this->member());
        [, $waitsVip] = $this->signedIn(person: $this->member());
        $forRegular = (string) $this->join($session, ['pricingLevelId' => $ids['Regular']], $waitsRegular)->assertStatus(201)->json('id');
        $forVip = (string) $this->join($session, ['pricingLevelId' => $ids['VIP']], $waitsVip)->assertStatus(201)->json('id');

        $this->work();
        $this->cancelOne($this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $vip->id)->sole());
        $this->offerSeats();

        $this->assertNotNull($this->entry($forVip)->opening_told_at, 'The VIP list is told.');
        $this->assertNull($this->entry($forRegular)->opening_told_at, 'The Regular list, still full, is not.');
        $this->buyWith($session, null, more: ['pricingLevelIds' => [$ids['VIP']]])->assertStatus(409)->assertJsonPath('error.code', 'sessionFull');
    }

    public function test_an_event_limited_by_its_own_number_keeps_one_list_and_the_level_is_chosen_as_the_seat_is_taken(): void
    {
        $session = $this->leveledSession([['Regular', 2000, 3000, null], ['VIP', 2000, 3000, 2500]], seats: 1);
        $ids = $this->levelIds($session);
        $holder = $this->member();
        $this->signAgreement($holder);
        $this->registerWith($holder, $session, null, ['pricingLevelIds' => [$ids['Regular']]])->assertStatus(201);
        [, $waiting] = $this->signedIn(person: $this->member());
        $id = (string) $this->join($session, [], $waiting)->assertStatus(201)->assertJsonMissingPath('pricingLevel')->json('id');

        $this->work();
        $this->cancelOne($this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $holder->id)->sole());
        $this->offerSeats();

        $this->callOperationFromRead('POST', '/api/v1/sessionWaitlistEntries/'.$id.'/purchases', ['pricingLevelIds' => [$ids['VIP']]], [...$waiting, 'Idempotency-Key' => 'take-'.$this->unknownId()->value])->assertStatus(201);
    }

    /**
     * A level's row key, by its name.
     *
     * @param  Session  $session  The session.
     * @param  string  $name  The level's name.
     */
    private function levelKeyOf(Session $session, string $name): int
    {
        return (int) DB::table('pricing_levels')->where('program_id', $session->program_id)->whereNull('retired_at')->where('name', $name)->value('id');
    }
}
