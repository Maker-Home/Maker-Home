<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Checkout\CheckoutTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\IncludedPages;
use Tests\Support\ItemAnswers as I;

/**
 * Free months on the member's Billing page, with the client faked: the membership's card says how many free months are
 * left with what they do on the plan's term, and the next charge draws the line a free month covers with the change
 * that takes its dues off, as the server answers it, for a plan paid by the month and one paid by the year (PAY-73,
 * PAY-32).
 */
final class FreeMonthsBillingTest extends CheckoutTestCase
{
    /**
     * The sentence of free months left on each term of plan, with the day the account says it renews.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function terms(): array
    {
        return [
            'monthly' => ['monthly', '2030-02-15', '3 free months left. Each covers one renewal.'],
            'yearly' => ['yearly', '2030-05-15', '3 free months left. Each moves your renewal one month later. Renews on 15 May 2030.'],
        ];
    }

    #[DataProvider('terms')]
    public function test_the_membership_says_how_many_free_months_are_left_and_what_they_do_on_the_plans_term(string $term, string $chargedOn, string $sentence): void
    {
        $this->signInAsMember([], [['freeMonthsLeft' => 3] + self::membershipResponse('good')]);
        $this->api->fallback('GET', '/api/v1/plans/'.A::id('plan'), 200, ['term' => $term] + I::plan('plan', 'Sample plan'));
        $this->scriptPage(null, [self::thing($chargedOn)]);

        $this->get('/portal/payments')->assertOk()->assertSee('<p data-testid="membershipFreeMonths">'.$sentence.'</p>', false);
    }

    public function test_the_membership_says_nothing_of_free_months_where_none_are_left(): void
    {
        $this->signInAsMember([], [self::membershipResponse('good')]);
        $this->scriptPage(null);

        $this->get('/portal/payments')->assertOk()->assertDontSee('data-testid="membershipFreeMonths"', false)->assertDontSee('free month');
    }

    /**
     * The next charge's line a free month covers, for a plan paid by the month and one paid by the year.
     *
     * @return array<string, array{string, int, string}>
     */
    public static function coveredLines(): array
    {
        return [
            'monthly' => ['Monthly membership', 2500, '-$25.00'],
            'yearly' => ['Yearly membership', 2055, '-$20.55'],
        ];
    }

    #[DataProvider('coveredLines')]
    public function test_the_next_charge_draws_the_line_a_free_month_covers_with_the_change_that_takes_its_dues_off(string $words, int $dues, string $shown): void
    {
        $this->signInAsMember([], [['freeMonthsLeft' => 1] + self::membershipResponse('good')]);
        $this->api->fallback('GET', '/api/v1/plans/'.A::id('plan'), 200, I::plan('plan', 'Sample plan'));
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];
        $this->scriptPage(['dueOn' => '2030-02-15', 'lines' => [['type' => 'membershipTerm', 'forId' => A::id('membership'), 'words' => $words, 'beforeTax' => $money(0),
            'priceChanges' => [['amount' => $money(-$dues), 'reason' => 'Free month: Ran the open night.', 'rule' => 'freeMonth']],
            'tax' => $money(0), 'taxes' => [], 'total' => $money(0), 'termStartsOn' => '2030-02-15', 'termEndsOn' => '2030-03-14']], 'tax' => $money(0), 'taxes' => [], 'total' => $money(0)]);

        $page = $this->get('/portal/payments')->assertOk();

        $page->assertSeeInOrder(['Next charge, on 15 Feb 2030', $words, '$0.00', 'Free month: Ran the open night.', $shown, 'Total, tax included', '$0.00']);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="paymentsNextChargePriceChange"'));
    }

    /**
     * The membership as the account bills it, with the day the server says it is next charged its price.
     *
     * @param  string  $chargedOn  That day.
     * @return array<string, mixed>
     */
    private static function thing(string $chargedOn): array
    {
        return ['etag' => '"rec1a639ba26c054ea08ddd8e7682058d"', 'type' => 'membershipTerm', 'forId' => A::id('membershipgood'), 'words' => 'Sample plan dues', 'termStartsOn' => '2030-01-15', 'termEndsOn' => '2030-02-14', 'state' => 'Paid',
            'paidThrough' => '2030-02-14', 'nextDueOn' => '2030-02-15', 'nextChargedOn' => $chargedOn, 'renewsByInvoice' => false, 'renewalHoldReasons' => []];
    }

    /**
     * Script the page's reads: the account with its next charge, and no invoices, payments or saved card.
     *
     * @param  ?array<string, mixed>  $nextCharge  The account's next charge; null for none.
     * @param  list<array<string, mixed>>  $things  What the account bills.
     */
    private function scriptPage(?array $nextCharge, array $things = []): void
    {
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];
        $person = '/api/v1/people/'.$this->personId;
        $this->api->respond('GET', $person.'/account', 200, IncludedPages::fold(['personId' => $this->personId, 'etag' => '"rd528b4dfdd572742dd755cb7f4403be3"', 'legacySubscriptions' => [], 'billingDay' => null, 'nextCharge' => $nextCharge,
            'owed' => $money(0), 'overdue' => $money(0), 'inCredit' => $money(0), 'savedMethod' => null, 'things' => $things], ['things', 'legacySubscriptions']));
        $this->api->respond('GET', $person.'/invoices', 200, A::list([]));
        $this->api->respond('GET', $person.'/payments', 200, A::list([]));
        $this->api->respond('GET', $person.'/paymentMethods', 200, A::list([]));
    }
}
