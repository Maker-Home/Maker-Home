<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\ItemAnswers as I;

/**
 * Free months on the admin's billing screens (docs/design.md PAY-73, PAY-32), with the client faked: a
 * payer's Billing tab says how many free months a membership has left, where it has any, and what they do
 * on its plan's term, with the day it renews on a yearly plan, leading to its page, and draws the next charge's line a free month covers with the change that takes its dues off, as
 * the server answers it, for a monthly and a yearly plan; the upcoming renewals mark a renewal a free month
 * covers as the server marks it.
 */
final class FreeMonthBillingTest extends AdminScreenTestCase
{
    /** An admin who reads a payer's billing. */
    private const array TREASURER = ['money.billingRun.view', 'money.account.chargeDue', 'money.membershipRenewal.delete', 'money.membershipRenewal.edit', 'money.account.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'members.membership.view', 'members.freeMonthGrant.view'];

    /**
     * The sentence of free months left on each term of plan, with the day the account says it renews.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function terms(): array
    {
        return [
            'monthly' => ['monthly', '2030-02-15', '2 free months left. Each covers one renewal.'],
            'yearly' => ['yearly', '2030-04-15', '2 free months left. Each moves their renewal one month later. Renews on 15 Apr 2030.'],
        ];
    }

    #[DataProvider('terms')]
    public function test_the_billing_tab_says_how_many_free_months_are_left_and_what_they_do_on_the_plans_term_leading_to_its_page(string $term, string $chargedOn, string $sentence): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer(['things' => [B::billedThing(['nextChargedOn' => $chargedOn])]], 2);
        $this->api->fallback('GET', '/api/v1/plans/'.A::id('plan'), 200, ['term' => $term] + I::plan('plan', 'Sample Plan'));

        $page = $this->get('/admin/people/'.A::id('payer').'/billing')->assertOk();

        $page->assertSeeInOrder(['Sample Plan dues', $sentence]);
        $page->assertSee('<div class="small" data-testid="freeMonthsLeft"><a href="http://localhost/admin/memberships/'.A::id('membership').'">'.$sentence.'</a></div>', false);
    }

    public function test_the_billing_tab_says_nothing_of_free_months_where_none_are_left(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer([], 0);

        $this->get('/admin/people/'.A::id('payer').'/billing')->assertOk()->assertDontSee('data-testid="freeMonthsLeft"', false)->assertDontSee('free month');
    }

    /**
     * The next charge's line a free month covers, for a plan paid by the month and one paid by the year.
     *
     * @return array<string, array{string, string, string, int, string}>
     */
    public static function coveredLines(): array
    {
        return [
            'monthly' => ['Sample Plan dues', '2030-02-15', '2030-03-14', 5000, '-$50.00'],
            'yearly' => ['Sample Yearly Plan dues', '2030-02-15', '2030-03-14', 4110, '-$41.10'],
        ];
    }

    #[DataProvider('coveredLines')]
    public function test_the_next_charge_draws_the_line_a_free_month_covers_with_the_change_that_takes_its_dues_off(string $words, string $from, string $to, int $dues, string $shown): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/plans/'.A::id('plan'), 200, I::plan('plan', 'Sample Plan'));
        $this->scriptPayer(['nextCharge' => ['dueOn' => $from, 'lines' => [self::coveredLine($words, $from, $to, $dues)], 'tax' => M::money(0), 'taxes' => [], 'total' => M::money(0)]], 1);

        $page = $this->get('/admin/people/'.A::id('payer').'/billing')->assertOk();

        $page->assertSeeInOrder(['Next charge', '$0.00 on 15 Feb 2030', $words, '$0.00', 'Free month: Ran the open night.', $shown, 'Owed now']);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="nextChargePriceChange"'));
    }

    public function test_the_upcoming_renewals_mark_a_renewal_a_free_month_covers_as_the_server_marks_it(): void
    {
        $this->signInHolding(self::TREASURER);
        $covered = B::upcomingRenewal(['things' => [[
            'type' => 'membershipTerm', 'forId' => A::id('membership'), 'words' => 'Sample Plan dues',
            'listPrice' => M::money(5000), 'termStartsOn' => M::DAY, 'termEndsOn' => '2030-02-14',
            'freeMonth' => true, 'renewsByInvoice' => false, 'renewalHoldReasons' => [],
        ]], 'listTotal' => M::money(0)]);
        $this->api->answer('GET', '/api/v1/upcomingRenewals', 200, ['items' => [$covered, B::upcomingRenewal()]]);

        $page = $this->get('/admin/billing/renewals?from=2030-01-01&until=2030-01-31')->assertOk();

        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="renewalFreeMonth"'), 'Only the renewal the server marks is marked.');
        $page->assertSeeInOrder(['Sample Plan dues', '$50.00', 'Free month', '$0.00', 'Sample Plan dues', '$50.00', '$50.00']);
    }

    /**
     * A line of the next charge a free month covers, as the account gives it: the dues taken off whole by
     * the free month's change.
     *
     * @param  string  $words  What the line says.
     * @param  string  $from  The term's first day.
     * @param  string  $to  The term's last day.
     * @param  int  $dues  The dues taken off, in cents.
     * @return array<string, mixed>
     */
    private static function coveredLine(string $words, string $from, string $to, int $dues): array
    {
        return ['type' => 'membershipTerm', 'forId' => A::id('membership'), 'words' => $words, 'beforeTax' => M::money(0),
            'priceChanges' => [['amount' => M::money(-$dues), 'reason' => 'Free month: Ran the open night.', 'rule' => 'freeMonth']],
            'tax' => M::money(0), 'taxes' => [], 'total' => M::money(0), 'termStartsOn' => $from, 'termEndsOn' => $to];
    }

    /**
     * Script the payer's person, account and membership reads, and their five lists empty.
     *
     * @param  array<string, mixed>  $account  The account's fields over the defaults.
     * @param  int  $freeMonthsLeft  The free months the membership has left.
     */
    private function scriptPayer(array $account, int $freeMonthsLeft): void
    {
        $person = '/api/v1/people/'.A::id('payer');
        $this->api->fallback('GET', $person, 200, A::person('payer', 'Sample Payer'));
        $this->api->fallback('GET', $person.'/account', 200, ['etag' => '"r4a814ebb12548d0b152eac4981502492"', ...M::account(), 'things' => [B::billedThing()], ...$account]);
        $this->api->fallback('GET', '/api/v1/memberships/'.A::id('membership'), 200, ['freeMonthsLeft' => $freeMonthsLeft] + B::membership());
        foreach (B::payerLists() as $list) {
            $this->api->fallback('GET', $list, 200, A::list([]));
        }
    }
}
