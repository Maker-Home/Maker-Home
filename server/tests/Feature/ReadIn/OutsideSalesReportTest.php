<?php

declare(strict_types=1);

namespace Tests\Feature\ReadIn;

use App\Contracts\Capabilities\PaymentOutsidePayment;
use App\Contracts\People\SignInAddresses;
use App\Enums\Catalogue\Permission;
use App\Services\Memberships\MembershipDays;
use App\Services\ReadIn\OutsideSales;
use App\Services\ReadIn\OutsideSalesReport;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Support\Carbon;
use Tests\ApiTestCase;
use Tests\Feature\PaymentReports\PaymentReportsTestCase;

/**
 * The report of the sales taken outside this system (docs/design.md PAY-61, PAY-63, REP-1): each sale on
 * the day it was taken and each refund of one on the day it went back, below nothing, with the payment
 * company, the place, the member it belongs to where one matched, and its amount, tax and donation,
 * totalled each currency apart; only the sales read by a past period's end; and refused to a caller
 * without the permission that views them.
 */
final class OutsideSalesReportTest extends PaymentReportsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::now()->startOfSecond());
    }

    public function test_its_rows_are_each_sale_on_its_day_and_each_refund_on_the_day_it_went_back_totalled(): void
    {
        $plugin = $this->fakePlugin();
        $member = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $member);
        $address = (string) $this->app->make(SignInAddresses::class)->of($member)?->value;
        $soldAt = $this->onDay(-5, 10);
        $this->record($plugin, $this->payment('sq-report-a', 2_000, $soldAt, tax: 140, donation: 500, address: $address));
        $this->record($plugin, $this->payment('sq-report-b', 700, $this->onDay(-3, 15)));
        $this->record($plugin, $this->payment('sq-report-before', 9_900, $this->onDay(-12, 10)));
        $this->record($plugin, $this->payment('sq-report-a', 2_000, $soldAt, tax: 140, donation: 500, address: $address, givenBack: 800, givenBackTax: 56, givenBackDonation: 500, changedAt: $this->onDay(-1, 9)));
        $days = $this->app->make(MembershipDays::class);

        $report = $this->app->make(OutsideSalesReport::class);
        $rows = $report->rows($this->week(), 100);
        $totals = $report->moneyTotals($this->week());

        $this->assertSame(
            [[$days->dayOf($soldAt), 'Sale', $member->display_name, 2_000, 140, 500], [$days->dayOf($this->onDay(-3, 15)), 'Sale', null, 700, null, null], [$days->dayOf($this->onDay(-1, 9)), 'Refund', $member->display_name, -800, -56, -500]],
            array_map(static fn (ReportRowValues $row): array => [$row->cells['day'], $row->cells['type'], $row->cells['person'], self::cents($row->cells['amount']), self::cents($row->cells['tax']), self::cents($row->cells['donation'])], $rows),
            'Each sale on its day, each refund on the day it went back and below nothing; a sale before the period is not in it.',
        );
        $this->assertSame([$member->public_id, null, $member->public_id], array_map(static fn (ReportRowValues $row): ?string => $row->personId?->value, $rows), 'A row of a member\'s sale is about them, and one of nobody is about nobody.');
        $this->assertSame([$plugin->name(), 'Front desk'], [$rows[0]->cells['company'], $rows[0]->cells['place']]);
        $this->assertEquals(['amount' => [new Money(1_900, 'USD')], 'tax' => [new Money(84, 'USD')], 'donation' => [new Money(0, 'USD')]], $totals);
        $this->assertTrue($report->holdsPersonalData());

        $past = new ReportQuery($days->dayOf($this->onDay(-6, 0)), $days->today(), $this->onDay(-4, 0));
        $this->assertSame([], $report->rows($past, 100), 'A run for a past moment shows only what was read by then.');
    }

    public function test_a_run_needs_the_permission_that_views_the_sales_and_answers_as_declared(): void
    {
        $plugin = $this->fakePlugin();
        $this->record($plugin, $this->payment('sq-report-api', 1_200, $this->onDay(-1, 12)));
        [, $without] = $this->signedIn([Permission::ReportsReportRun]);
        [, $with] = $this->signedIn([Permission::ReportsReportRun, Permission::MoneyOutsideSaleView, Permission::MembersPersonView]);
        $days = $this->app->make(MembershipDays::class);
        $body = ['from' => Carbon::parse($days->today())->subDays(6)->format('Y-m-d'), 'to' => $days->today()];

        $this->callOperation('POST', '/api/v1/reports/outsideSales/runs', $body, $without)->assertStatus(403)->assertJsonPath('error.permission', 'money.outsideSale.view');
        $this->assertContains('outsideSales', array_column((array) $this->callOperation('GET', '/api/v1/reports', null, $with)->assertStatus(200)->json('items'), 'key'));

        $run = $this->callOperation('POST', '/api/v1/reports/outsideSales/runs', $body, $with)->assertStatus(202);

        $this->assertAnswersAsDeclared($run);
        $this->assertSame('done', $run->json('state'));
        $this->assertContains(['column' => 'type', 'value' => 'Sale', 'currency' => null], ApiTestCase::withoutTags((array) $run->json('result.rows.0.cells')));
    }

    /**
     * Write a payment as the reading does.
     *
     * @param  InstalledPlugin  $plugin  The plugin that reported it.
     * @param  PaymentOutsidePayment  $payment  The payment.
     */
    private function record(InstalledPlugin $plugin, PaymentOutsidePayment $payment): void
    {
        $this->assertNotNull($plugin->recordId);
        $this->app->make(OutsideSales::class)->record($plugin->recordId, $payment);
    }

    /**
     * A payment taken at the register, in cents of dollars.
     *
     * @param  string  $id  The company's id for it.
     * @param  int  $amount  What was taken.
     * @param  \DateTimeImmutable  $at  When.
     * @param  ?int  $tax  The tax collected.
     * @param  ?int  $donation  What of it was a donation.
     * @param  ?string  $address  The customer's email address.
     * @param  ?int  $givenBack  What was given back so far.
     * @param  ?int  $givenBackTax  The tax given back.
     * @param  ?int  $givenBackDonation  What of the donation was given back.
     * @param  ?\DateTimeImmutable  $changedAt  When the company last changed it.
     */
    private function payment(string $id, int $amount, \DateTimeImmutable $at, ?int $tax = null, ?int $donation = null, ?string $address = null, ?int $givenBack = null, ?int $givenBackTax = null, ?int $givenBackDonation = null, ?\DateTimeImmutable $changedAt = null): PaymentOutsidePayment
    {
        $money = static fn (?int $cents): ?Money => $cents === null ? null : new Money($cents, 'USD');

        return new PaymentOutsidePayment($id, null, new Money($amount, 'USD'), $money($tax), $at, 'Front desk', $address, null, $money($givenBack), $money($givenBackTax), $money($donation), $money($givenBackDonation), $changedAt);
    }

    /**
     * A moment of a day counted from today, at an hour of the organization's day.
     *
     * @param  int  $days  Days from today; a negative count goes back.
     * @param  int  $hour  The hour.
     */
    private function onDay(int $days, int $hour): \DateTimeImmutable
    {
        $organization = $this->app->make(MembershipDays::class);

        return $organization->startOf(Carbon::parse($organization->today())->addDays($days)->format('Y-m-d'))->modify('+'.$hour.' hours');
    }

    /**
     * The query of the last week up to now.
     */
    private function week(): ReportQuery
    {
        $days = $this->app->make(MembershipDays::class);
        $today = $days->today();

        return new ReportQuery(Carbon::parse($today)->subDays(6)->format('Y-m-d'), $today, $days->momentOf($today));
    }

    /**
     * The minor units of a cell of money; null for an empty one.
     *
     * @param  string|int|bool|Money|null  $cell  The cell.
     */
    private static function cents(string|int|bool|Money|null $cell): ?int
    {
        return $cell instanceof Money ? $cell->amount : null;
    }
}
