<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\People\AffiliationType;
use App\Models\People\Person;
use App\Models\Pricing\DiscountCode;
use App\Services\People\Affiliations;
use App\Services\Pricing\DiscountCodeRule;
use App\Support\ActedBy;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\PriceAdjustment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Refusal;

/**
 * The price rule of a discount for the holders of an affiliation (docs/design.md PAY-17, MEM-23): a discount that
 * applies by itself comes off each line whose person holds its affiliation on the day, named with its words; a
 * typed code and such a discount never add up, the one that takes more off applies and a tie goes to the
 * typed code; a typed code limited to holders is refused in the one wording where no line's person holds
 * it, and applies only to the lines of those who do; an affiliation ended, or expired, gives nothing; a line that
 * may not be discounted takes nothing. The discount code's operations take the affiliation type and whether it
 * applies by itself, and refuse one that applies by itself without a type or with a number of uses.
 */
final class AffiliationDiscountRuleTest extends PricingTestCase
{
    private AffiliationType $type;

    private Person $recorder;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->type = $this->pricing->affiliationType();
        [$this->recorder] = $this->signedIn();
    }

    public function test_a_discount_that_applies_by_itself_comes_off_a_holders_line_with_its_words_and_not_off_anothers(): void
    {
        $this->pricing->affiliationDiscount($this->type, 200000);
        [$holder] = $this->signedIn();
        [$other] = $this->signedIn();
        $this->pricing->recordAffiliation($holder, $this->type, $this->recorder);

        [$held, $notHeld] = $this->quote([$this->item(2000), $this->item(2000, $other)], $holder);

        $this->assertSame([[-400, 'Student price', DiscountCodeRule::BY_ITSELF]], $this->adjustmentsOf($held));
        $this->assertSame([], $notHeld->adjustments);
    }

    public function test_the_better_of_a_typed_code_and_a_discount_that_applies_by_itself_applies_never_both_and_a_tie_goes_to_the_code(): void
    {
        $this->pricing->affiliationDiscount($this->type, 200000);
        [$holder] = $this->signedIn();
        $this->pricing->recordAffiliation($holder, $this->type, $this->recorder);
        $smaller = $this->pricing->shareCode(100000);
        $bigger = $this->pricing->shareCode(300000);
        $same = $this->pricing->shareCode(200000);

        $this->assertSame([[-400, 'Student price', DiscountCodeRule::BY_ITSELF]], $this->adjustmentsOf($this->quote([$this->item(2000)], $holder, $smaller->code)[0]));
        $this->assertSame([[-600, 'A sample discount', DiscountCodeRule::NAME]], $this->adjustmentsOf($this->quote([$this->item(2000)], $holder, $bigger->code)[0]));
        $this->assertSame([[-400, 'A sample discount', DiscountCodeRule::NAME]], $this->adjustmentsOf($this->quote([$this->item(2000)], $holder, $same->code)[0]));
    }

    public function test_a_typed_code_for_holders_is_refused_in_the_one_wording_where_nobody_holds_it_and_applies_only_to_holders_lines(): void
    {
        $code = $this->pricing->holdersCode($this->type, 500000);
        [$payer] = $this->signedIn();
        [$child] = $this->signedIn();

        $refused = $this->quoteOrRefusal([$this->item(2000), $this->item(1000, $child)], $payer, $code->code);
        $unknown = $this->quoteOrRefusal([$this->item(2000)], $payer, 'NO-SUCH-CODE');
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertInstanceOf(Refusal::class, $unknown);
        $this->assertSame([RefusalCode::CodeRefused, $unknown->message, $unknown->devMessage], [$refused->code, $refused->message, $refused->devMessage]);

        $this->pricing->recordAffiliation($child, $this->type, $this->recorder);
        [$payers, $childs] = $this->quote([$this->item(2000), $this->item(1000, $child)], $payer, $code->code);
        $this->assertSame([], $payers->adjustments);
        $this->assertSame([[-500, 'A sample discount', DiscountCodeRule::NAME]], $this->adjustmentsOf($childs));
    }

    public function test_an_affiliation_ended_or_run_out_gives_nothing_on_the_day(): void
    {
        $this->pricing->affiliationDiscount($this->type);
        [$ended] = $this->signedIn();
        [$expired] = $this->signedIn();
        $affiliation = $this->pricing->recordAffiliation($ended, $this->type, $this->recorder);
        $this->app->make(Affiliations::class)->end($affiliation, 'No longer enrolled', ActedBy::person($this->recorder));
        $this->pricing->recordAffiliation($expired, $this->type, $this->recorder, $this->fixture->day(3));

        $this->assertSame([], $this->quote([$this->item(2000)], $ended)[0]->adjustments);
        $this->assertCount(1, $this->quote([$this->item(2000)], $expired, null, $this->fixture->day(3))[0]->adjustments, 'It holds on the day it expires.');
        $this->assertSame([], $this->quote([$this->item(2000)], $expired, null, $this->fixture->day(4))[0]->adjustments);
    }

    public function test_a_line_that_may_not_be_discounted_takes_nothing(): void
    {
        $this->pricing->affiliationDiscount($this->type);
        [$holder] = $this->signedIn();
        $this->pricing->recordAffiliation($holder, $this->type, $this->recorder);

        [$line] = $this->quote([new DueItem(InvoiceLineType::ClassSeat, 'sample'.$this->ids->next()->value, 'Change of option', new Money(1000, 'USD'), discountable: false)], $holder);

        $this->assertSame([], $line->adjustments);
    }

    public function test_the_operations_take_the_type_and_whether_it_applies_by_itself_and_refuse_what_cannot_stand(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeCreate, Permission::MoneyDiscountCodeEdit, Permission::MembersPersonView]);
        $body = static fn (array $more): array => ['code' => 'AFFILIATION-'.strtoupper(bin2hex(random_bytes(4))), 'words' => 'Student price', 'shareOffMillionths' => 200000, ...$more];

        $made = $this->callOperationFromRead('POST', '/api/v1/discountCodes', $body(['affiliationTypeId' => $this->type->public_id, 'appliesByItself' => true]), $as)
            ->assertStatus(201)->assertJsonPath('affiliationType.id', $this->type->public_id)->assertJsonPath('affiliationType.name', $this->type->name)->assertJsonPath('appliesByItself', true);
        $this->callOperationFromRead('POST', '/api/v1/discountCodes', $body(['appliesByItself' => true]), $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['appliesByItself']]]);
        $this->callOperationFromRead('POST', '/api/v1/discountCodes', $body(['affiliationTypeId' => $this->type->public_id, 'appliesByItself' => true, 'usesAllowed' => 5]), $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['appliesByItself']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/discountCodes/'.$made->json('id'), ['usesPerPerson' => 1], $as)->assertStatus(400);
        $this->callOperationFromRead('PATCH', '/api/v1/discountCodes/'.$made->json('id'), ['appliesByItself' => false, 'usesPerPerson' => 1], $as)->assertStatus(200)->assertJsonPath('appliesByItself', false);

        $stored = $this->stored(DiscountCode::class)->where('public_id', $made->json('id'))->sole();
        $this->assertSame([$this->type->id, false, 1], [$stored->affiliation_type_id, $stored->applies_by_itself, $stored->uses_per_person]);
    }

    /**
     * A line of a fee, for a person where it is not the payer's.
     *
     * @param  int  $amount  Its price, in cents.
     * @param  ?Person  $for  Whom it is for; null for the payer.
     */
    private function item(int $amount, ?Person $for = null): DueItem
    {
        return new DueItem(InvoiceLineType::Fee, 'sample'.$this->ids->next()->value, 'A sample line', new Money($amount, 'USD'), personId: $for?->public_id);
    }

    /**
     * The priced lines of a quote that must price.
     *
     * @param  list<DueItem>  $items  The things.
     * @param  Person  $payer  Who pays.
     * @param  ?string  $code  The code typed.
     * @param  ?string  $day  The day; today when null.
     * @return list<PricedLine>
     */
    private function quote(array $items, Person $payer, ?string $code = null, ?string $day = null): array
    {
        $result = $this->quoteOrRefusal($items, $payer, $code, $day);
        $this->assertIsArray($result, $result instanceof Refusal ? $result->devMessage : '');

        return $result;
    }

    /**
     * What a quote answers.
     *
     * @param  list<DueItem>  $items  The things.
     * @param  Person  $payer  Who pays.
     * @param  ?string  $code  The code typed.
     * @param  ?string  $day  The day; today when null.
     * @return list<PricedLine>|Refusal
     */
    private function quoteOrRefusal(array $items, Person $payer, ?string $code = null, ?string $day = null): array|Refusal
    {
        return $this->app->make(PriceQuotes::class)->quote(new PriceRequest($items, $day ?? $this->fixture->day(0), $payer->public_id, $code));
    }

    /**
     * A line's adjustments as amount, words and rule.
     *
     * @param  PricedLine  $line  The line.
     * @return list<array{0: int, 1: string, 2: string}>
     */
    private function adjustmentsOf(PricedLine $line): array
    {
        return array_map(static fn (PriceAdjustment $adjustment): array => [$adjustment->amount->amount, $adjustment->reason, $adjustment->rule], $line->adjustments);
    }
}
