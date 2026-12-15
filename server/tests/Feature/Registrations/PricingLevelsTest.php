<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Models\Ledger\InvoiceLine;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\Sessions\PricingLevel;
use App\Models\Sessions\Session;
use App\Services\Pricing\PricingQuotes;
use App\Services\Programs\Programs;
use App\Services\Sessions\SessionRepository;
use App\Support\Programs\ProgramChange;
use App\Support\Purchases\PurchasesSettings;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Sessions\PricingLevelInput;
use Database\Fixtures\PricingFixture;
use Illuminate\Support\Facades\DB;

/**
 * A session's pricing levels at registering (docs/design.md EVT-43, EVT-5, EVT-6, PAY-67): each person
 * registered chooses a level, one purchase may hold several, and each seat and its materials fee are priced
 * by its level, as two lines whose words name the level where the session offers several. A level's number
 * is counted as seats are, held seats among them, so a level whose number is reached is sold out and
 * choosing it is refused while another still has room. A retired level is offered to nobody new and stays
 * with whoever holds it. A session with one level needs no choice. The calendar gives the lowest amount the
 * caller would pay across the levels offered and not sold out, and the free filter keeps a session only
 * where every level costs nothing. A registration and each roster row name their level, and a line is set
 * apart in a tax class for one level.
 */
final class PricingLevelsTest extends WalkInsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The price quote of the server, so each line is priced as registering prices it.
        $this->swap(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::PublicWriting), 1000);
        $this->settings->set(PurchasesSettings::OPEN_PER_ADDRESS, 1000);
    }

    public function test_a_purchase_of_mixed_levels_prices_each_seat_and_fee_by_its_level_and_each_line_names_its_level(): void
    {
        $session = $this->leveledSession([['Regular', 2000, 3000, 500], ['VIP', 2000, 3000, 2500]]);
        $ids = $this->levelIds($session);

        $opened = $this->buyWith($session, null, more: ['children' => [['name' => 'Sample Child', 'dateOfBirth' => now()->subYears(12)->format('Y-m-d')]], 'pricingLevelIds' => [$ids['Regular'], $ids['VIP']]])->assertStatus(201);

        // The buyer's seat at 30.00 with its fee of 5.00, the child's at 30.00 with its fee of 25.00.
        $this->assertSame(9000, $opened->json('purchase.price.total.amount'));
        $words = array_column((array) $opened->json('purchase.price.lines'), 'words');
        $this->assertSame(['Seat at Sample kit class (Regular)', 'Materials for Sample kit class (Regular)', 'Seat at Sample kit class (VIP)', 'Materials for Sample kit class (VIP)'], $words);
        $this->assertEqualsCanonicalizing([$ids['Regular'] => 1, $ids['VIP'] => 1], $this->heldOf($session), 'The purchase holds a seat of each level.');

        $this->pay((string) $opened->json('purchase.id'), (string) $opened->json('secret'));
        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->orderBy('id')->firstOrFail();
        $levels = $this->stored(Registration::class)->where('session_id', $session->id)->orderBy('id')->pluck('pricing_level_id')->all();
        $this->assertSame([$this->keyOf($ids['Regular']), $this->keyOf($ids['VIP'])], $levels, 'Each registration keeps its level.');
        $this->assertSame([3000, 500, 3000, 2500], $this->stored(InvoiceLine::class)->where('invoice_id', $registration->invoice_id)->orderBy('id')->pluck('amount')->all());
    }

    public function test_a_level_whose_number_is_reached_is_sold_out_held_seats_among_it_while_another_still_has_room(): void
    {
        $session = $this->leveledSession([['Regular', 2000, 3000, null], ['VIP', 2000, 3000, 2500, 1]], seats: 5);
        $ids = $this->levelIds($session);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)
            ->assertJsonPath('severalPricingLevels', true)->assertJsonPath('pricingLevels.1.soldOut', false)->assertJsonPath('lowestPrice.amount', 3000);

        $this->buyWith($session, null, more: ['pricingLevelIds' => [$ids['VIP']]])->assertStatus(201);

        $read = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200);
        $read->assertJsonPath('pricingLevels.1.soldOut', true)->assertJsonPath('pricingLevels.0.soldOut', false)->assertJsonPath('seats.limit', null);
        $refused = $this->buyWith($session, null, more: ['pricingLevelIds' => [$ids['VIP']]])->assertStatus(409)->assertJsonPath('error.code', 'pricingLevelSoldOut');
        $this->assertSame('That option is sold out. Choose another.', $refused->json('error.message'));
        $this->assertSame(['pricingLevelIds.0'], array_keys((array) $refused->json('error.fields')));
        $this->buyWith($session, null, more: ['pricingLevelIds' => [$ids['Regular']]])->assertStatus(201);
        [, $admin] = $this->signedIn([Permission::EventsRegistrationCreate, Permission::MembersPersonView]);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/registrations', ['personId' => $this->member()->public_id, 'reason' => 'At the desk.', 'withoutCharge' => true, 'pricingLevelId' => $ids['VIP']], [...$admin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'pricingLevelSoldOut');
    }

    public function test_several_levels_ask_a_choice_for_each_person_and_an_event_with_one_level_asks_none(): void
    {
        $session = $this->leveledSession([['Regular', 2000, 3000, null], ['VIP', 2000, 3000, 2500]]);
        $member = $this->member();
        $this->signAgreement($member);

        $this->buyWith($session, null)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['pricingLevelIds.0']]]);
        $this->registerWith($member, $session, null, ['expectedTotal' => ['amount' => 0, 'currency' => self::CURRENCY]])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['pricingLevelIds.0']]]);
        $this->buyWith($session, null, more: ['pricingLevelIds' => [$this->unknownId()->value]])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->buyWith($session, null, more: ['pricingLevelIds' => [$this->levelIds($session)['VIP'], $this->levelIds($session)['VIP']]])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['pricingLevelIds']]]);

        $one = $this->openClass(seats: 5);
        $this->buyWith($one, null)->assertStatus(201);
        $this->callOperation('GET', '/api/v1/sessions/'.$one->public_id)->assertStatus(200)->assertJsonPath('severalPricingLevels', false)->assertJsonCount(1, 'pricingLevels');
    }

    public function test_a_member_registers_with_a_saved_method_at_the_level_chosen_and_the_registration_names_it(): void
    {
        $session = $this->leveledSession([['Regular', 2000, 3000, null], ['VIP', 2500, 3000, 2500]]);
        $ids = $this->levelIds($session);
        $member = $this->member();
        $this->signAgreement($member);

        $made = $this->registerWith($member, $session, null, ['pricingLevelIds' => [$ids['VIP']]])->assertStatus(201);

        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->sole();
        $this->assertSame([$this->keyOf($ids['VIP']), 2500], [$registration->pricing_level_id, $registration->price_amount]);
        $this->assertSame(5000, $made->json('charge.amount.amount'), 'The member\'s 25.00 and the level\'s fee of 25.00.');
        [, $reader] = $this->signedIn(person: $member);
        $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $reader)->assertStatus(200)
            ->assertJsonPath('pricingLevel', ['id' => $ids['VIP'], 'name' => 'VIP']);
        [, $roster] = $this->signedIn([Permission::EventsRosterView, Permission::EventsRegistrationView, Permission::MembersPersonView]);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $roster)->assertStatus(200)
            ->assertJsonPath('items.0.pricingLevel', ['id' => $ids['VIP'], 'name' => 'VIP']);
    }

    public function test_the_quote_prices_the_level_named_and_needs_one_where_there_are_several(): void
    {
        $session = $this->leveledSession([['Regular', 2000, 3000, 500], ['VIP', 2000, 3000, 2500]]);
        $ids = $this->levelIds($session);

        $this->callOperationFromRead('POST', '/api/v1/quotePrice', ['type' => 'materialsFee', 'thingId' => $session->public_id, 'pricingLevelId' => $ids['VIP']])->assertStatus(200)
            ->assertJsonPath('lines.0.listPrice.amount', 2500)->assertJsonPath('lines.0.words', 'Materials for Sample kit class (VIP)');
        $this->callOperationFromRead('POST', '/api/v1/quotePrice', ['items' => [['type' => 'classSeat', 'thingId' => $session->public_id, 'pricingLevelId' => $ids['Regular']], ['type' => 'materialsFee', 'thingId' => $session->public_id, 'pricingLevelId' => $ids['Regular']]]])->assertStatus(200)
            ->assertJsonPath('total.amount', 2500);
        $this->callOperationFromRead('POST', '/api/v1/quotePrice', ['type' => 'classSeat', 'thingId' => $session->public_id])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
    }

    public function test_a_retired_level_is_offered_to_nobody_new_and_stays_with_whoever_holds_it(): void
    {
        $session = $this->leveledSession([['Regular', 2000, 3000, null], ['VIP', 2000, 3000, 2500]]);
        $ids = $this->levelIds($session);
        $member = $this->member();
        $this->signAgreement($member);
        $this->registerWith($member, $session, null, ['pricingLevelIds' => [$ids['VIP']]])->assertStatus(201);
        $changed = $this->app->make(Programs::class)->change($this->programOf($session), new ProgramChange(null, null, [new PricingLevelInput($ids['Regular'], 'Regular', null, $this->money(2000), $this->money(3000), null, null)], false, null, false, null, null));

        $this->assertInstanceOf(Program::class, $changed);
        $this->assertNotNull($this->stored(PricingLevel::class)->where('public_id', $ids['VIP'])->sole()->retired_at, 'Retired, never deleted.');
        $this->buyWith($session, null, more: ['pricingLevelIds' => [$ids['VIP']]])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->buyWith($session, null)->assertStatus(201);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)->assertJsonCount(1, 'pricingLevels')->assertJsonPath('severalPricingLevels', false);
        [, $manager] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $manager)->assertStatus(200)->assertJsonCount(2, 'pricingLevels')->assertJsonPath('pricingLevels.1.retired', true);
        $this->assertSame($this->keyOf($ids['VIP']), $this->stored(Registration::class)->where('person_id', $member->id)->sole()->pricing_level_id);
    }

    public function test_the_calendar_gives_the_lowest_price_from_the_levels_and_free_only_where_every_level_costs_nothing(): void
    {
        $priced = $this->leveledSession([['Regular', 2000, 3000, 500], ['Budget', 1000, 1500, null]]);
        $free = $this->leveledSession([['Bring your own', 0, 0, null], ['Borrow', 0, 0, null]]);
        $fee = $this->leveledSession([['Bring your own', 0, 0, null], ['Borrow', 0, 0, 500]]);

        $this->callOperation('GET', '/api/v1/sessions/'.$priced->public_id)->assertStatus(200)->assertJsonPath('priceFor', 'nonmember')->assertJsonPath('lowestPrice.amount', 1500);
        $span = 'from='.$this->at(-1)->format('Y-m-d').'&until='.$this->at(30)->format('Y-m-d').'&categoryId='.$this->category->id;
        $listed = array_column((array) $this->callOperation('GET', '/api/v1/sessions?'.$span.'&free=true')->assertStatus(200)->json('items'), 'id');
        $this->assertContains($free->public_id, $listed);
        $this->assertNotContains($fee->public_id, $listed, 'A level with a materials fee is not free.');
        $this->assertNotContains($priced->public_id, $listed);
    }

    public function test_one_levels_line_is_set_apart_in_a_tax_class_by_naming_it(): void
    {
        $session = $this->leveledSession([['Regular', 2000, 3000, null], ['VIP', 2000, 3000, 2500]]);
        $ids = $this->levelIds($session);
        $class = $this->app->make(PricingFixture::class)->taxClass(taxed: false);
        [, $as] = $this->signedIn([Permission::MoneyTaxClassEdit, Permission::EventsProgramView]);
        $path = '/api/v1/programs/'.$this->programOf($session)->public_id.'/lineTypes/materialsFee/taxClass';

        $this->callOperationFromRead('PUT', $path, ['taxClassKey' => $class->key], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['pricingLevelId']]]);
        $this->callOperationFromRead('PUT', $path, ['taxClassKey' => $class->key, 'pricingLevelId' => $ids['VIP']], $as)->assertStatus(200)
            ->assertJsonPath('taxClasses', [['lineType' => 'materialsFee', 'taxClassKey' => $class->key, 'pricingLevelId' => $ids['VIP']]]);

        $this->assertSame([null, $class->key], [$this->stored(PricingLevel::class)->where('public_id', $ids['Regular'])->sole()->materials_fee_tax_class_key, $this->stored(PricingLevel::class)->where('public_id', $ids['VIP'])->sole()->materials_fee_tax_class_key]);
    }

    public function test_a_class_over_or_canceled_records_its_levels_and_its_registrations_move_onto_them(): void
    {
        $session = $this->twoPriceClass(member: 3000, nonmember: 4500, materials: 800);
        $member = $this->member();
        $this->signAgreement($member);
        $this->registerWith($member, $session, null)->assertStatus(201);
        $programLevel = $this->stored(PricingLevel::class)->where('program_id', $session->program_id)->sole();

        $this->app->make(SessionRepository::class)->cancel($session, 'The instructor is ill.');

        $copy = $this->stored(PricingLevel::class)->where('session_id', $session->id)->sole();
        $this->assertSame([3000, 4500, 800], [$copy->member_price_amount, $copy->nonmember_price_amount, $copy->materials_fee_amount]);
        $this->assertSame($copy->id, $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->sole()->pricing_level_id, 'The registration names the copy.');
        $this->assertNotSame($programLevel->id, $copy->id);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)->assertJsonPath('pricingLevels.0.id', $copy->public_id);
    }

    /**
     * The seats each level's open purchases hold at a session, by the levels' public ids.
     *
     * @param  Session  $session  The session.
     * @return array<string, int>
     */
    private function heldOf(Session $session): array
    {
        return array_map(static fn (mixed $seats): int => (int) $seats, DB::table('session_purchase_seats')
            ->join('session_purchases', 'session_purchases.id', '=', 'session_purchase_seats.session_purchase_id')
            ->join('pricing_levels', 'pricing_levels.id', '=', 'session_purchase_seats.pricing_level_id')
            ->where('session_purchases.session_id', $session->id)->groupBy('pricing_levels.public_id')
            ->selectRaw('pricing_levels.public_id, sum(session_purchase_seats.seats) as seats')->pluck('seats', 'public_id')->all());
    }

    /**
     * A level's row key, by its public id.
     *
     * @param  string  $id  The public id.
     */
    private function keyOf(string $id): int
    {
        return $this->stored(PricingLevel::class)->where('public_id', $id)->sole()->id;
    }
}
