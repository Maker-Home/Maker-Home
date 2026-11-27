<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Events\EventAudience;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Events\EventBook;
use App\Services\Pricing\PricingQuotes;
use App\Services\Pricing\TaxTable;
use App\Support\Events\EventInput;
use App\Support\Events\MeetingInput;
use App\Support\Events\PricingLevelInput;
use App\Support\Purchases\PurchasesSettings;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use Database\Fixtures\EventFixture;
use Database\Fixtures\PricingFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;

/**
 * What the read of an event walk-in code gives of its event (docs/design.md EVT-40, EVT-2, EVT-3): while
 * the code is the caller's to use, `open`, or being paid for or used by their own purchase or registration,
 * the event whole, an event for members included, and what its one seat costs them, the seat and the
 * materials fee together with any tax on them, which is what the purchase then totals and the saved
 * method is then charged; neither for a code that has ended or is another person's, nor for a wrong secret. The
 * read costs the same statements however many people teach the event.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class EventWalkInCodeReadTest extends EventWalkInsTestCase
{
    /** The tax rate set on the taxed lines: 7.5 percent, in millionths. */
    private const int RATE = 75000;

    #[Group('slow')]
    public function test_an_open_code_gives_the_event_whole_and_the_price_of_its_seat_to_each_caller(): void
    {
        $everyone = $this->openClass(member: 2500, nonmember: 4000);
        $members = $this->membersClass(price: 3000);
        $callers = ['a visitor' => [], 'a member' => $this->signedIn(person: $this->member())[1], 'a person signed in who is no member' => $this->signedIn(person: $this->nonmemberWithCard())[1]];
        $prices = [
            'for everyone' => [$everyone, ['a visitor' => 4000, 'a member' => 2500, 'a person signed in who is no member' => 4000]],
            'for members' => [$members, ['a visitor' => 3000, 'a member' => 3000, 'a person signed in who is no member' => 3000]],
        ];

        foreach ($prices as $which => [$event, $expected]) {
            $code = $this->code($event);
            foreach ($callers as $who => $as) {
                $read = $this->readAs($code, $as);
                $this->assertWhole($read, $event, "{$which}, {$who}");
                $this->assertSame(['amount' => $expected[$who], 'currency' => self::CURRENCY], ApiTestCase::withoutTags($read->json('price')), "{$which}, {$who}");
            }
        }
        $this->assertSame(['amount' => 0, 'currency' => self::CURRENCY], ApiTestCase::withoutTags($this->readAs($this->code($this->openClass(nonmember: 0, member: 0)), [])->assertJsonPath('event.id', fn (string $id): bool => $id !== '')->json('price')), 'A free seat costs nothing, said as 0.');
    }

    #[Group('slow')]
    public function test_the_price_is_the_total_the_purchase_and_the_saved_method_charge_whatever_is_taxed(): void
    {
        $lapsedMembership = $this->fixture->lapsed();
        $lapsed = $this->stored(Person::class)->whereKey($lapsedMembership->person_id)->sole();
        $this->savedFake($lapsed, $this->plugin, 'succeeded');
        $this->signAgreement($lapsed);
        // The price quote of the server, with its tax table, in place of the base's stand-in.
        $this->app->instance(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        // Every visitor here calls from one address, and each makes a purchase.
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::PublicWriting), 1000);
        $this->settings->set(PurchasesSettings::OPEN_PER_ADDRESS, 1000);
        $pricing = $this->app->make(PricingFixture::class);
        $table = $this->app->make(TaxTable::class);
        $taxings = ['neither' => [], 'the seat' => [InvoiceLineType::ClassSeat], 'the fee' => [InvoiceLineType::MaterialsFee], 'both' => [InvoiceLineType::ClassSeat, InvoiceLineType::MaterialsFee]];

        foreach ($taxings as $taxed => $types) {
            $pricing->taxClass(['Sample sales tax' => self::RATE], $types);
            $everyone = $this->pricedEvent(EventAudience::Everyone, 2500, 4000, 700);
            $members = $this->pricedEvent(EventAudience::Members, 3000, null, 700);
            $freeWithFee = $this->pricedEvent(EventAudience::Everyone, 0, 0, 900);
            $free = $this->pricedEvent(EventAudience::Everyone, 0, 0, null);
            $cases = [
                'a visitor' => [$everyone, null, 4000, 700],
                'a member' => [$everyone, $this->member(), 2500, 700],
                'a lapsed member' => [$everyone, $lapsed, 4000, 700],
                'a visitor at an event for members with no nonmember\'s price' => [$members, null, 3000, 700],
                'a visitor at a free seat with a fee' => [$freeWithFee, null, 0, 900],
                'a member at a free seat with a fee' => [$freeWithFee, $this->member(), 0, 900],
                'a visitor at a free seat with none' => [$free, null, 0, 0],
                'a member at a free seat with none' => [$free, $this->member(), 0, 0],
            ];
            foreach ($cases as $who => [$event, $person, $seat, $fee]) {
                $what = "{$who}, tax on {$taxed}";
                $expected = $seat + $fee + self::taxOn($seat, in_array(InvoiceLineType::ClassSeat, $types, true)) + self::taxOn($fee, in_array(InvoiceLineType::MaterialsFee, $types, true));
                $as = $person === null ? [] : $this->signedIn(person: $person)[1];
                $price = $this->readAs($this->code($event), $as)->json('price');
                $this->assertSame(['amount' => $expected, 'currency' => self::CURRENCY], ApiTestCase::withoutTags($price), "{$what}: the read");
                $opened = $this->answered($this->buyWith($event, $this->code($event), $person), 201, "{$what}: the purchase");
                $this->assertSame($expected, $opened->json('purchase.price.total.amount'), "{$what}: the purchase totals what was read");
                if ($person !== null) {
                    $charged = $this->answered($this->registerWith($person, $event, $this->code($event)), 201, "{$what}: the saved method")->json('charge.amount.amount');
                    $this->assertSame($expected === 0 ? null : $expected, $charged, "{$what}: the saved method is charged what was read");
                }
            }
            foreach ($types as $type) {
                $this->assertNotInstanceOf(Refusal::class, $table->putTypeInClass($type, null, null));
            }
        }
    }

    #[Group('slow')]
    public function test_a_code_ended_or_another_persons_gives_neither_and_the_callers_own_gives_both(): void
    {
        $event = $this->openClass(seats: 5);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $member = $this->member();
        $as = $this->signedIn(person: $member)[1];

        $ended = $this->code($event, $teacher);
        $this->code($event, $teacher);
        $this->assertNeither($this->readAs($ended, $as), 'ended', 'ended');

        $paying = $this->code($event, $teacher);
        $this->answered($this->buyWith($event, $paying, $member), 201, 'the member by another card');
        $this->assertWhole($this->readAs($paying, $as), $event, 'paying by their own purchase');
        $this->assertNeither($this->readAs($paying, []), 'paying', 'paying, to a visitor');
        $this->assertNeither($this->readAs($paying, $this->signedIn(person: $this->member())[1]), 'paying', 'paying, to another member');

        $used = $this->code($event, $teacher);
        $this->answered($this->registerWith($member, $event, $used), 201, 'the member by saved method');
        $this->assertWhole($this->readAs($used, $as), $event, 'paying by their own registration');
        $this->work();
        $this->assertWhole($this->readAs($used, $as), $event, 'used by their own registration');
        $this->assertNeither($this->readAs($used, []), 'used', 'used, to a visitor');

        $open = $this->code($event, $teacher);
        $wrong = $this->callOperation('GET', '/api/v1/eventWalkInCodes/'.$open['id'].'?secret=not-'.urlencode($open['secret']), headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertArrayNotHasKey('event', (array) $wrong->json());
        $this->assertArrayNotHasKey('price', (array) $wrong->json());
    }

    public function test_the_read_costs_the_same_statements_however_many_teach_the_event(): void
    {
        // The price quote of the server, whose statements the read's own count.
        $this->app->instance(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        $member = $this->member();
        $as = $this->signedIn(person: $member)[1];
        $costs = [];
        foreach ([1, 3] as $count) {
            $event = $this->openClass(seats: 5);
            $teachers = [];
            for ($at = 0; $at < $count; $at++) {
                $teachers[] = $this->people->withSignIn();
            }
            $this->teach($event, $teachers);
            $code = $this->code($event, $teachers[0]);
            $this->assertWhole($this->readAs($code, $as), $event, "{$count} teaching");
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $this->assertWhole($this->readAs($code, $as), $event, "{$count} teaching");
                $costs[$count] = count(DB::getQueryLog());
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
        }
        $this->assertSame($costs[1], $costs[3]);
    }

    /**
     * The tax on one line at the rate, rounded on its own to the nearest minor unit, half up; nothing
     * where the line is not taxed.
     *
     * @param  int  $amount  The line's amount, in minor units.
     * @param  bool  $taxed  Whether its type is in the taxed class.
     */
    private static function taxOn(int $amount, bool $taxed): int
    {
        return $taxed ? intdiv($amount * self::RATE + 500000, 1000000) : 0;
    }

    /**
     * An event made through the part, published, starting ten days from now, with ten seats.
     *
     * @param  EventAudience  $audience  Who can come.
     * @param  int  $member  The member's price, in minor units.
     * @param  ?int  $nonmember  The nonmember's price; null for none stated.
     * @param  ?int  $fee  The materials fee; null for none.
     */
    private function pricedEvent(EventAudience $audience, int $member, ?int $nonmember, ?int $fee): Event
    {
        $start = $this->at(10);
        $book = $this->app->make(EventBook::class);
        $event = $book->create(new EventInput(
            pricingLevels: [new PricingLevelInput(null, null, null, $this->money($member), $nonmember === null ? null : $this->money($nonmember), $fee === null ? null : $this->money($fee), null)],
            sent: ['title', 'categoryIds', 'whoCanCome', 'seats', 'pricingLevels'],
            title: 'Sample priced event',
            categoryIds: [$this->category->id],
            audience: $audience,
            seats: 10,
        ), null, EventFixture::area($this->ground->area()), [new MeetingInput(null, $start, $start->modify('+2 hours'))]);
        $this->assertInstanceOf(Event::class, $event);
        $published = $book->publish($event);
        $this->assertInstanceOf(Event::class, $published);

        return $published;
    }

    /**
     * Read a code with its secret, as a caller.
     *
     * @param  array{id: string, secret: string}  $code  The code.
     * @param  array<string, string>  $as  The caller's headers; none for a visitor.
     * @return TestResponse<Response>
     */
    private function readAs(array $code, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/eventWalkInCodes/'.$code['id'].'?secret='.urlencode($code['secret']), headers: $as)->assertStatus(200);
    }

    /**
     * Hold a read to the event given whole.
     *
     * @param  TestResponse<Response>  $read  The read's answer.
     * @param  Event  $event  The event.
     * @param  string  $what  What was read.
     */
    private function assertWhole(TestResponse $read, Event $event, string $what): void
    {
        $this->assertSame($event->public_id, $read->json('event.id'), $what);
        $this->assertIsArray($read->json('event.pricingLevels'), "{$what}: the event is given whole.");
    }

    /**
     * Hold a read to neither the event nor the price.
     *
     * @param  TestResponse<Response>  $read  The read's answer.
     * @param  string  $status  The code's status.
     * @param  string  $what  What was read.
     */
    private function assertNeither(TestResponse $read, string $status, string $what): void
    {
        $this->assertSame($status, $read->json('status'), $what);
        $this->assertArrayNotHasKey('event', (array) $read->json(), $what);
        $this->assertArrayNotHasKey('price', (array) $read->json(), $what);
    }
}
