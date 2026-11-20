<?php

declare(strict_types=1);

namespace Plugins\Square\Tests;

use App\Contracts\Capabilities\PaymentOutsidePage;
use App\Contracts\Capabilities\PaymentOutsidePayment;
use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;
use Plugins\Square\SquarePlugin;

/**
 * What of a register sale the Square plugin reads as a donation (docs/design.md PAY-18, PAY-61): only
 * where the setting names catalogue items or categories, a line of a variation whose item, category or
 * reporting category is named, shared among the order's payments as its tax is, with what of it a refund
 * gave back; never a line that names no variation; and when Square last changed the payment.
 */
final class SquareDonationReadingTest extends TestCase
{
    /** The plugin's world, fresh for each test. */
    private SquareHarness $harness;

    /**
     * A fresh world.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new SquareHarness;
    }

    /**
     * With the setting empty no sale is a donation and the catalogue is never read.
     */
    public function test_with_the_setting_empty_no_sale_is_a_donation_and_the_catalogue_is_never_read(): void
    {
        [, $variation] = $this->harness->square->catalogueItem();
        $sale = $this->harness->square->registerSaleOfLines([[$variation, 1000]]);
        $this->harness->clock->advance(60);

        $first = $this->firstPage($this->harness->plugin());
        $named = $this->harness->plugin(['donationCatalogIds' => ' '])->readOutsidePayments($this->period());

        $this->assertSame([$sale], self::ids($first->payments));
        $this->assertNull($first->payments[0]->donation, 'The setting starts empty, so nothing is read as a donation until an admin fills it.');
        $this->assertNull($first->payments[0]->givenBackDonation);
        $this->assertInstanceOf(PaymentOutsidePage::class, $named);
        $this->assertNull($named->payments[0]->donation, 'A setting of blanks names nothing.');
        $this->assertSame([], $this->harness->square->requestsTo('POST', 'catalog/batch-retrieve'), 'No catalogue call is made where no donation is set.');
    }

    /**
     * A line is a donation by its item, a category, a reporting category or the deprecated category, and never another or a custom amount.
     */
    public function test_a_line_is_a_donation_by_its_item_a_category_a_reporting_category_or_the_deprecated_category_and_never_another_or_a_custom_amount(): void
    {
        $square = $this->harness->square;
        [$category, $reporting, $deprecated] = [$square->catalogueCategory(), $square->catalogueCategory(), $square->catalogueCategory()];
        [$donationItem, $byItem] = $square->catalogueItem();
        [, $byCategory] = $square->catalogueItem([$square->catalogueCategory(), $category]);
        [, $byReporting] = $square->catalogueItem([], $reporting);
        [, $byDeprecated] = $square->catalogueItem([], null, $deprecated);
        [, $other] = $square->catalogueItem([$square->catalogueCategory()], $square->catalogueCategory());
        $mixed = $square->registerSaleOfLines([[$byItem, 1000], [$other, 500], [null, 300]], 50);
        $inCategory = $square->registerSaleOfLines([[$byCategory, 700]]);
        $inReporting = $square->registerSaleOfLines([[$byReporting, 400], [$other, 100]]);
        $inDeprecated = $square->registerSaleOfLines([[$byDeprecated, 250]]);
        $plain = $square->registerSaleOfLines([[$other, 900], [null, 2000]]);
        $this->harness->clock->advance(60);

        $page = $this->firstPage($this->plugin("{$donationItem}, {$category},{$reporting}, {$deprecated}"));

        $this->assertSame([$mixed, $inCategory, $inReporting, $inDeprecated, $plain], self::ids($page->payments));
        $this->assertSame([1000, 700, 400, 250, null], self::donations($page->payments), 'Only the lines of a named item or category are a donation; a line of another item and a custom amount never are.');
        $this->assertSame([1800, 50], [$page->payments[0]->amount->amount, $page->payments[0]->tax?->amount], 'The rest of the reading stands.');
        $asked = $square->requestsTo('POST', 'catalog/batch-retrieve');
        $this->assertCount(1, $asked, 'The page\'s variations are read in one call of the catalogue.');
        $body = $asked[0]->data();
        $this->assertTrue($body['include_related_objects'] ?? null, 'A variation is read with its item.');
        $names = is_array($body['object_ids'] ?? null) ? $body['object_ids'] : [];
        sort($names);
        $wanted = [$byItem, $byCategory, $byReporting, $byDeprecated, $other];
        sort($wanted);
        $this->assertSame($wanted, $names, 'Each variation is asked for once, and a custom amount names none.');
    }

    /**
     * An order paid in two parts shares its donation as its tax is shared.
     */
    public function test_an_order_paid_in_two_parts_shares_its_donation_as_its_tax_is_shared(): void
    {
        [$item, $variation] = $this->harness->square->catalogueItem();
        [, $other] = $this->harness->square->catalogueItem();
        $parts = $this->harness->square->registerSaleInParts([1000, 500], 150, null, null, [[$variation, 600], [$other, 900]]);
        $this->harness->clock->advance(60);

        $page = $this->firstPage($this->plugin($item));

        $this->assertSame($parts, self::ids($page->payments));
        $this->assertSame([400, 200], self::donations($page->payments), 'The donation is counted once, shared by the amounts, the rest to the last.');
        $this->assertSame([100, 50], array_map(static fn (PaymentOutsidePayment $payment): ?int => $payment->tax?->amount, $page->payments));
    }

    /**
     * A refund of the donation line gives back the donation, one of another line does not, and each says when it changed.
     */
    public function test_a_refund_of_the_donation_line_gives_back_the_donation_and_one_of_another_line_does_not_and_each_says_when_it_changed(): void
    {
        $square = $this->harness->square;
        [$item, $variation] = $square->catalogueItem();
        [, $other] = $square->catalogueItem();
        $donationBack = $square->registerSaleOfLines([[$variation, 1000], [$other, 500]]);
        $otherBack = $square->registerSaleOfLines([[$variation, 1000], [$other, 500]]);
        $this->harness->clock->advance(60);
        $before = $this->firstPage($this->plugin($item));
        $this->harness->clock->advance(86_400);
        $square->refundAtRegister($donationBack, 1000, 0, [[$variation, 1000]]);
        $square->refundAtRegister($otherBack, 500, 0, [[$other, 500]]);
        $changed = $this->harness->clock->now();
        $this->harness->clock->advance(60);
        $later = new \DateTimeImmutable('@'.(SquareHarness::START + 86_400));

        $after = $this->plugin($item)->readOutsidePayments(new PaymentPeriodRequest($later, $later->modify('+1 hour'), new PaymentPageRequest('1:')));

        $this->assertEquals([new \DateTimeImmutable('@'.SquareHarness::START), new \DateTimeImmutable('@'.SquareHarness::START)], [$before->payments[0]->changedAt, $before->payments[1]->changedAt], 'A payment not changed since it was made says so by its updated time.');
        $this->assertInstanceOf(PaymentOutsidePage::class, $after);
        $this->assertSame([$donationBack, $otherBack], self::ids($after->payments), 'Each changed in the later period, so it is read again as it now stands.');
        [$first, $second] = $after->payments;
        $this->assertSame([1000, 1000, 1000], [$first->donation?->amount, $first->givenBack?->amount, $first->givenBackDonation?->amount], 'The donation line given back gives back the donation.');
        $this->assertSame([1000, 500, null], [$second->donation?->amount, $second->givenBack?->amount, $second->givenBackDonation?->amount], 'Another line given back gives back nothing of the donation.');
        $this->assertEquals([$changed, $changed], [$first->changedAt, $second->changedAt], 'When it changed is the payment\'s updated time, so money given back later is counted on the day it went back.');
        $this->assertCount(2, array_filter($square->requests(), static fn (Request $request): bool => str_contains($request->url(), '/v2/refunds/')), 'Each refund is read once, for its tax and its lines both.');
    }

    /**
     * A donation id not of square's form reads nothing as a donation and the self-test says so.
     */
    public function test_a_donation_id_not_of_square_s_form_reads_nothing_as_a_donation_and_the_self_test_says_so(): void
    {
        [$item, $variation] = $this->harness->square->catalogueItem();
        $this->harness->square->registerSaleOfLines([[$variation, 1000]]);
        $this->harness->clock->advance(60);
        $plugin = $this->plugin("{$item}, not an id!");

        $page = $this->firstPage($plugin);
        $test = $plugin->selfTest();
        $clean = $this->plugin($item)->selfTest();

        $this->assertNull($page->payments[0]->donation, 'One id not of Square\'s form keeps the whole setting from being read.');
        $this->assertSame([], $this->harness->square->requestsTo('POST', 'catalog/batch-retrieve'));
        $this->assertTrue($test->passed, $test->detail);
        $this->assertStringContainsString('A donation id set is not one of Square\'s ids, so no register sale is read as a donation.', $test->detail);
        $this->assertStringNotContainsString('donation', $clean->detail);
    }

    /**
     * The catalogue refusing the call refuses the page as unavailable.
     */
    public function test_the_catalogue_refusing_the_call_refuses_the_page_as_unavailable(): void
    {
        [$item, $variation] = $this->harness->square->catalogueItem();
        $this->harness->square->registerSaleOfLines([[$variation, 1000]]);
        $this->harness->clock->advance(60);
        $this->harness->square->failingOn = ['POST catalog/batch-retrieve'];

        $page = $this->plugin($item)->readOutsidePayments($this->period());

        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertSame(RefusalCode::Unavailable, $page->code, 'The core reads the period again, as it does when an order cannot be read.');
    }

    /**
     * One return of the donation paid back to two payments gives each no more of the donation than its own share, so 19.00 of 25.00 is reported.
     *
     * The refunds name only their payments and amounts, and the return order its lines, so nothing says
     * which payment's money bought which line: the card's 20.00 back cannot all be donation when only
     * 14.00 of the card was, and the 6.00 past its share is not moved to the cash, whose own 5.00 back is
     * all that it gave back.
     */
    public function test_one_return_of_the_donation_paid_back_to_two_payments_gives_each_no_more_of_the_donation_than_its_own_share_so_19_of_25_is_reported(): void
    {
        [$item, $variation, $card, $cash] = $this->saleInTwoParts();
        $this->harness->clock->advance(86_400);
        $this->harness->square->returnAtRegister([$card => 2000, $cash => 500], [[$variation, 2500]]);
        $this->harness->clock->advance(60);

        $page = $this->changedPage($this->plugin($item));

        $this->assertSame([$card, $cash], self::ids($page->payments));
        $this->assertSame([[1400, 2000, 1400], [1100, 500, 500]], self::givenBackOf($page->payments), 'Each payment gives back the donation its own refund returned, held to its share of the donation and to what it gave back.');
    }

    /**
     * One return given back to two payments gives out its donation in the order of the refunds, never past what it returned.
     */
    public function test_one_return_given_back_to_two_payments_gives_out_its_donation_in_the_order_of_the_refunds_never_past_what_it_returned(): void
    {
        $read = [];
        foreach ([true, false] as $cardFirst) {
            $this->harness = new SquareHarness;
            $square = $this->harness->square;
            [$item, $variation] = $square->catalogueItem();
            [, $other] = $square->catalogueItem();
            [$card, $cash] = $square->registerSaleInParts([2000, 1570], 0, null, null, [[$variation, 1000], [$variation, 1000], [$other, 1570]]);
            $this->harness->clock->advance(86_400);
            $square->returnAtRegister($cardFirst ? [$card => 2000, $cash => 570] : [$cash => 570, $card => 2000], [[$variation, 1000], [$other, 1570]]);
            $this->harness->clock->advance(60);
            $page = $this->changedPage($this->plugin($item));
            $byId = array_combine(self::ids($page->payments), self::givenBackOf($page->payments));
            $read[] = [$byId[$card] ?? null, $byId[$cash] ?? null];
        }

        $this->assertSame([[1120, 2000, 1000], [880, 570, null]], $read[0], 'The card\'s refund came first and takes the whole 10.00 the return gave back of the donation; nothing is left for the cash.');
        $this->assertSame([[1120, 2000, 430], [880, 570, 570]], $read[1], 'The cash\'s refund came first and takes what it gave back; the card is given the rest of the 10.00.');
    }

    /**
     * A payment read again alone reports all that its own refund gave back of the donation.
     */
    public function test_a_payment_read_again_alone_reports_all_that_its_own_refund_gave_back_of_the_donation(): void
    {
        [$item, $variation, $card, $cash] = $this->saleInTwoParts();
        $this->harness->clock->advance(86_400);
        $this->harness->square->refundAtRegister($cash, 500, 0, [[$variation, 500]]);
        $this->harness->clock->advance(60);

        $page = $this->changedPage($this->plugin($item));

        $this->assertSame([$cash], self::ids($page->payments), 'Only the cash payment changed, so it alone is read again.');
        $this->assertSame([[1100, 500, 500]], self::givenBackOf($page->payments), 'None of its refund is given to the card, which is not read again.');
        $this->assertNotContains($card, self::ids($page->payments));
    }

    /**
     * A refund that gave back more of the donation than the payment's share is held to the share.
     */
    public function test_a_refund_that_gave_back_more_of_the_donation_than_the_payment_s_share_is_held_to_the_share(): void
    {
        [$item, $variation, $card] = $this->saleInTwoParts();
        $this->harness->clock->advance(86_400);
        $this->harness->square->refundAtRegister($card, 2000, 0, [[$variation, 2500]]);
        $this->harness->clock->advance(60);

        $page = $this->changedPage($this->plugin($item));

        $this->assertSame([$card], self::ids($page->payments));
        $this->assertSame([[1400, 2000, 1400]], self::givenBackOf($page->payments), 'The card gives back no more of the donation than its share of it, though the return named more and its refund was larger.');
    }

    /**
     * A part refund smaller than the donation is held to what was given back.
     */
    public function test_a_part_refund_smaller_than_the_donation_is_held_to_what_was_given_back(): void
    {
        [$item, $variation] = $this->harness->square->catalogueItem();
        [, $other] = $this->harness->square->catalogueItem();
        $sale = $this->harness->square->registerSaleOfLines([[$variation, 1000], [$other, 500]]);
        $this->harness->clock->advance(86_400);
        $this->harness->square->refundAtRegister($sale, 400, 0, [[$variation, 1000]]);
        $this->harness->clock->advance(60);

        $page = $this->changedPage($this->plugin($item));

        $this->assertSame([[1000, 400, 400]], self::givenBackOf($page->payments), 'No more of the donation is given back than the payment gave back in all.');
    }

    /**
     * A donation past what the payment took is held to what it took.
     */
    public function test_a_donation_past_what_the_payment_took_is_held_to_what_it_took(): void
    {
        [$item, $variation] = $this->harness->square->catalogueItem();
        $this->harness->square->registerSaleInParts([800], 0, null, null, [[$variation, 1000]]);
        $this->harness->clock->advance(60);

        $page = $this->firstPage($this->plugin($item));

        $this->assertSame([800], self::donations($page->payments), 'A payment is no more a donation than what it took.');
    }

    /**
     * Two refunds of one payment add up and a second read counts nothing twice.
     */
    public function test_two_refunds_of_one_payment_add_up_and_a_second_read_counts_nothing_twice(): void
    {
        [$item, $variation] = $this->harness->square->catalogueItem();
        [, $other] = $this->harness->square->catalogueItem();
        $sale = $this->harness->square->registerSaleOfLines([[$variation, 1000], [$other, 500]]);
        $this->harness->clock->advance(86_400);
        $this->harness->square->refundAtRegister($sale, 300, 0, [[$variation, 300]]);
        $this->harness->square->refundAtRegister($sale, 200, 0, [[$variation, 200]]);
        $this->harness->clock->advance(60);
        $plugin = $this->plugin($item);

        $first = $this->changedPage($plugin);
        $second = $this->changedPage($plugin);

        $this->assertSame([[1000, 500, 500]], self::givenBackOf($first->payments), 'What each refund gave back of the donation is added up.');
        $this->assertSame(self::givenBackOf($first->payments), self::givenBackOf($second->payments), 'A second read reads the same, counting nothing twice.');
        $this->assertCount(4, array_filter($this->harness->square->requests(), static fn (Request $request): bool => str_contains($request->url(), '/v2/refunds/')), 'Each read reads each refund once.');
    }

    /**
     * A refund that names no line given back gives back nothing of the donation and is warned of once for the read.
     */
    public function test_a_refund_that_names_no_line_given_back_gives_back_nothing_of_the_donation_and_is_warned_of_once_for_the_read(): void
    {
        $square = $this->harness->square;
        [$item, $variation] = $square->catalogueItem();
        [, $other] = $square->catalogueItem();
        $noLines = $square->registerSaleOfLines([[$variation, 1000], [$other, 500]]);
        $noOrder = $square->registerSaleOfLines([[$variation, 700]]);
        $plain = $square->registerSaleOfLines([[$other, 900]]);
        $this->harness->clock->advance(86_400);
        $square->refundAtRegister($noLines, 300, 0);
        $square->refundWithoutReturnOrder($noOrder, 200);
        $square->refundAtRegister($plain, 100, 0);
        $this->harness->clock->advance(60);

        $page = $this->changedPage($this->plugin($item));

        $this->assertSame([$noLines, $noOrder, $plain], self::ids($page->payments));
        $this->assertSame([[1000, 300, null], [700, 200, null], [null, 100, null]], self::givenBackOf($page->payments), 'Nothing is guessed of what a refund by an amount returned.');
        $warnings = array_values(array_filter($this->harness->log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning'));
        $this->assertCount(1, $warnings, 'One warning for the read.');
        $this->assertSame(['refunds' => 2], $warnings[0]['context'], 'It names how many refunds touch an order that holds a donation, and nothing else.');
    }

    /**
     * A sale of a donation line of 25.00 and another line of 10.70, paid 20.00 by card and 15.70 in cash,
     * so the donation is shared 14.00 and 11.00.
     *
     * @return array{0: string, 1: string, 2: string, 3: string} The donation item, its variation, the card's payment and the cash's.
     */
    private function saleInTwoParts(): array
    {
        [$item, $variation] = $this->harness->square->catalogueItem();
        [, $other] = $this->harness->square->catalogueItem();
        [$card, $cash] = $this->harness->square->registerSaleInParts([2000, 1570], 70, null, null, [[$variation, 2500], [$other, 1070]]);
        $this->harness->clock->advance(60);

        return [$item, $variation, $card, $cash];
    }

    /**
     * The first page of the register's payments changed in the hour a day after the world's start, made
     * before it.
     *
     * @param  SquarePlugin  $plugin  The plugin.
     */
    private function changedPage(SquarePlugin $plugin): PaymentOutsidePage
    {
        $later = new \DateTimeImmutable('@'.(SquareHarness::START + 86_400));
        $page = $plugin->readOutsidePayments(new PaymentPeriodRequest($later, $later->modify('+1 hour'), new PaymentPageRequest('1:')));
        $this->assertInstanceOf(PaymentOutsidePage::class, $page);

        return $page;
    }

    /**
     * Each payment's donation, what was given back of it, and what of the donation was given back, in cents.
     *
     * @param  list<PaymentOutsidePayment>  $payments  The payments.
     * @return list<list<?int>>
     */
    private static function givenBackOf(array $payments): array
    {
        return array_map(static fn (PaymentOutsidePayment $payment): array => [$payment->donation?->amount, $payment->givenBack?->amount, $payment->givenBackDonation?->amount], $payments);
    }

    /**
     * The plugin with the donation setting given.
     *
     * @param  string  $donationCatalogIds  The setting.
     */
    private function plugin(string $donationCatalogIds): SquarePlugin
    {
        return $this->harness->plugin(['donationCatalogIds' => $donationCatalogIds]);
    }

    /**
     * The first page of the payments taken outside in the hour around the world's start: the register's,
     * made in it.
     *
     * @param  SquarePlugin  $plugin  The plugin.
     */
    private function firstPage(SquarePlugin $plugin): PaymentOutsidePage
    {
        $page = $plugin->readOutsidePayments($this->period());
        $this->assertInstanceOf(PaymentOutsidePage::class, $page);

        return $page;
    }

    /**
     * The hour around the world's start.
     */
    private function period(): PaymentPeriodRequest
    {
        return new PaymentPeriodRequest(new \DateTimeImmutable('@'.(SquareHarness::START - 3600)), new \DateTimeImmutable('@'.(SquareHarness::START + 3600)));
    }

    /**
     * Square's ids of some payments.
     *
     * @param  list<PaymentOutsidePayment>  $payments  The payments.
     * @return list<string>
     */
    private static function ids(array $payments): array
    {
        return array_map(static fn (PaymentOutsidePayment $payment): string => $payment->companyReference, $payments);
    }

    /**
     * What of each payment was a donation, in cents.
     *
     * @param  list<PaymentOutsidePayment>  $payments  The payments.
     * @return list<?int>
     */
    private static function donations(array $payments): array
    {
        return array_map(static fn (PaymentOutsidePayment $payment): ?int => $payment->donation?->amount, $payments);
    }
}
