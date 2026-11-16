<?php

declare(strict_types=1);

namespace Tests\Unit\Admin\Money;

use App\ApiClient\LedgerInvoiceState;
use App\ApiClient\LedgerInvoiceType;
use App\Http\Controllers\Admin\Money\Invoices\InvoiceFilters;
use PHPUnit\Framework\TestCase;

/**
 * The filters of the list of invoices (docs/design.md ADM-1, R526): read from a query with every value
 * the list does not take dropped, written back as the list's address, and read from an invoice's `from`
 * only where it is the address of this site's list.
 */
final class InvoiceFiltersTest extends TestCase
{
    private const string PERSON = 'PersonPersonPerson0001';

    public function test_a_query_gives_only_the_filters_the_list_takes(): void
    {
        $filters = InvoiceFilters::fromQuery(['personId' => self::PERSON, 'type' => 'renewal', 'state' => 'void', 'overdue' => 'no', 'raisedFrom' => '2030-01-01', 'raisedBefore' => '2030-13-01', 'cursor' => 'next', 'other' => 'x']);

        $this->assertSame(self::PERSON, $filters->personId);
        $this->assertSame(LedgerInvoiceType::Renewal, $filters->type);
        $this->assertSame(LedgerInvoiceState::Void, $filters->state);
        $this->assertFalse($filters->overdue);
        $this->assertSame('2030-01-01', $filters->raisedFrom);
        $this->assertNull($filters->raisedBefore, 'A day that is not one is dropped.');
        $this->assertSame('next', $filters->cursor);
        $this->assertSame(4, $filters->active(), 'The payer is not counted as a filter chosen on the list.');
        $this->assertSame('/admin/invoices?personId='.self::PERSON.'&type=renewal&state=void&overdue=no&raisedFrom=2030-01-01&cursor=next', $filters->address());
    }

    public function test_values_it_does_not_take_are_dropped(): void
    {
        $filters = InvoiceFilters::fromQuery(['personId' => 'short', 'type' => 'gift', 'state' => ['open'], 'overdue' => 'maybe']);

        $this->assertSame([], $filters->query());
        $this->assertSame('/admin/invoices', $filters->address());
    }

    public function test_only_the_address_of_this_sites_list_is_read_as_the_list(): void
    {
        $this->assertSame(['state' => 'open'], InvoiceFilters::fromAddress('/admin/invoices?state=open')?->query());
        $this->assertSame([], InvoiceFilters::fromAddress('/admin/invoices')?->query());
        $this->assertNull(InvoiceFilters::fromAddress(null));
        $this->assertNull(InvoiceFilters::fromAddress(''));
        $this->assertNull(InvoiceFilters::fromAddress('https://elsewhere.example/admin/invoices?state=open'));
        $this->assertNull(InvoiceFilters::fromAddress('//elsewhere.example/admin/invoices'));
        $this->assertNull(InvoiceFilters::fromAddress('/admin/payments?state=open'));
        $this->assertNull(InvoiceFilters::fromAddress('/admin/invoices/../people'));
    }

    public function test_a_day_is_the_start_of_that_day_in_the_organizations_time_zone(): void
    {
        $moment = InvoiceFilters::moment('2030-01-15', new \DateTimeZone('America/New_York'));

        $this->assertSame('2030-01-15T00:00:00-05:00', $moment?->format(\DATE_ATOM));
        $this->assertNull(InvoiceFilters::moment(null, new \DateTimeZone('UTC')));
    }
}
