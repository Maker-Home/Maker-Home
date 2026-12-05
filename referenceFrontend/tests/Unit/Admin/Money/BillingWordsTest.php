<?php

declare(strict_types=1);

namespace Tests\Unit\Admin\Money;

use App\ApiClient\BillingRunOutcome;
use App\ApiClient\DiscountCode;
use App\ApiClient\Money;
use App\ApiClient\RecoveryCaseStanding;
use App\ApiClient\RenewalHoldReason;
use App\ApiClient\TaxRate;
use App\Http\Controllers\Admin\Money\Taxes\TaxForms;
use App\Services\Admin\Money\OrganizationDays;
use App\Support\Admin\BillingWords;
use PHPUnit\Framework\TestCase;

/**
 * The words of the billing, recovery, tax and discount code pages: a rate as a percentage and back, where
 * each rate of a class stands on a day, where a code stands, which cases are open, which holds an admin
 * resumes, a day read from a field, and the key a new tax class is given.
 */
final class BillingWordsTest extends TestCase
{
    public function test_a_rate_in_millionths_reads_as_a_percentage_and_a_percentage_typed_reads_back(): void
    {
        $this->assertSame('7.5%', BillingWords::percent(75000));
        $this->assertSame('6%', BillingWords::percent(60000));
        $this->assertSame('0.0125%', BillingWords::percent(125));
        $this->assertSame('100%', BillingWords::percent(1000000));
        $this->assertSame(75000, BillingWords::millionths('7.5'));
        $this->assertSame(12500, BillingWords::millionths(' 1.25% '));
        $this->assertSame(0, BillingWords::millionths('0'));
        $this->assertNull(BillingWords::millionths('100.5'));
        $this->assertNull(BillingWords::millionths('7.12345'));
        $this->assertNull(BillingWords::millionths('-1'));
        $this->assertNull(BillingWords::millionths('seven'));
    }

    public function test_each_rate_of_a_class_is_in_force_replaced_or_starts_later_by_its_tax(): void
    {
        $rates = [
            new TaxRate('County tax', 10000, '2030-01-01'),
            new TaxRate('State tax', 50000, '2029-01-01'),
            new TaxRate('State tax', 60000, '2030-01-01'),
            new TaxRate('State tax', 61000, '2030-01-01'),
            new TaxRate('State tax', 70000, '2030-06-01'),
        ];

        $this->assertSame(['In force', 'Replaced', 'Replaced', 'In force', 'Starts later'], BillingWords::rateStatuses($rates, '2030-01-15'));
    }

    public function test_a_code_is_ended_scheduled_expired_used_up_or_active(): void
    {
        $code = static fn (array $fields): DiscountCode => new DiscountCode(...[
            'id' => 'code',
            'etag' => '"r9bf45dd8f5a8ae8420a8097e4700ea3a"', 'code' => 'SAMPLE-CODE', 'words' => 'Sample', 'lineType' => null, 'amountOff' => new Money(1000, 'USD'), 'shareOffMillionths' => null,
            'forPersonId' => null, 'usesAllowed' => 5, 'usesPerPerson' => null, 'uses' => 1, 'startsOn' => '2030-01-01', 'endsOn' => null, 'endedAt' => null, 'affiliationType' => null, 'appliesByItself' => false,
            'createdAt' => new \DateTimeImmutable, 'updatedAt' => new \DateTimeImmutable, ...$fields,
        ]);

        $this->assertSame('Active', BillingWords::codeStatus($code([]), '2030-01-15'));
        $this->assertSame('Ended', BillingWords::codeStatus($code(['endedAt' => new \DateTimeImmutable]), '2030-01-15'));
        $this->assertSame('Scheduled', BillingWords::codeStatus($code(['startsOn' => '2030-02-01']), '2030-01-15'));
        $this->assertSame('Expired', BillingWords::codeStatus($code(['endsOn' => '2030-01-14']), '2030-01-15'));
        $this->assertSame('Active', BillingWords::codeStatus($code(['endsOn' => '2030-01-15']), '2030-01-15'), 'A code is good through its last day.');
        $this->assertSame('Used up', BillingWords::codeStatus($code(['uses' => 5]), '2030-01-15'));
        $this->assertSame('$10.00', BillingWords::takesOff($code([])));
        $this->assertSame('25%', BillingWords::takesOff($code(['amountOff' => null, 'shareOffMillionths' => 250000])));
    }

    public function test_the_open_cases_and_the_holds_an_admin_resumes(): void
    {
        $this->assertTrue(BillingWords::caseIsOpen(RecoveryCaseStanding::WithAdmins));
        $this->assertFalse(BillingWords::caseIsOpen(RecoveryCaseStanding::Recovered));
        $this->assertFalse(BillingWords::caseIsOpen(RecoveryCaseStanding::Ended));
        $this->assertTrue(BillingWords::holdIsResumed(RenewalHoldReason::TermRefunded));
        $this->assertFalse(BillingWords::holdIsResumed(RenewalHoldReason::LegacySubscription));
        $this->assertSame('Skipped', BillingWords::runOutcome(BillingRunOutcome::LeftOut));
        $this->assertSame('Some new outcome', BillingWords::runOutcome('someNewOutcome'));
    }

    public function test_the_days_since_a_moment_never_fall_below_nothing(): void
    {
        $now = new \DateTimeImmutable('2030-01-20T12:00:00Z');

        $this->assertSame(5, BillingWords::daysSince(new \DateTimeImmutable('2030-01-15T09:30:00Z'), $now));
        $this->assertSame(0, BillingWords::daysSince(new \DateTimeImmutable('2030-01-21T09:30:00Z'), $now));
    }

    public function test_a_day_is_read_from_a_field_only_as_a_real_day(): void
    {
        $this->assertSame('2030-02-28', OrganizationDays::day('2030-02-28'));
        $this->assertNull(OrganizationDays::day('2030-02-30'));
        $this->assertNull(OrganizationDays::day(''));
        $this->assertNull(OrganizationDays::day(null));
    }

    public function test_a_new_tax_class_takes_a_key_from_its_name_and_never_one_taken(): void
    {
        $this->assertSame('goodsTakenHome', TaxForms::keyFor('Goods taken home', []));
        $this->assertSame('goods3', TaxForms::keyFor('Goods', ['goods', 'goods2']));
        $this->assertSame('percentRate', TaxForms::keyFor('7 percent rate', []));
        $this->assertNull(TaxForms::keyFor('  -- 12 ', []));
    }
}
