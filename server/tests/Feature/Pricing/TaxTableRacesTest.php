<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Enums\Ledger\InvoiceLineType;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Pricing\ConcurrentTaxTableChange;
use Tests\Support\Pricing\ReleasesProcessesTogether;

/**
 * Two requests on one part of the tax table sent together (docs/design.md PAY-66; the TaxTable header):
 * each runs in a process of its own, released together from a gate, so they truly meet. Of two requests
 * that first make one class, or that first put one type of line in two classes, the named lock lets one
 * write first and the other after it, and neither is answered with an error.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TaxTableRacesTest extends PricingTestCase
{
    use ReleasesProcessesTogether;

    public function test_two_requests_sent_together_that_first_make_one_class_both_answer_and_make_it_once(): void
    {
        $key = 'race'.$this->ids->next()->value;
        $gate = 'test.gate:taxClass-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [ConcurrentTaxTableChange::command('', $key, $gate), ConcurrentTaxTableChange::command('', $key, $gate)]);

        $this->assertSame(['set', 'set'], $responses);
        $this->assertSame(1, DB::table('tax_classes')->where('key', $key)->count());
    }

    public function test_two_requests_sent_together_that_first_place_one_type_both_answer_and_leave_one_row(): void
    {
        $placed = DB::table('line_type_tax_classes')->pluck('line_type')->all();
        $unplaced = array_values(array_filter(InvoiceLineType::cases(), static fn (InvoiceLineType $type): bool => ! in_array($type->value, $placed, true)));
        $type = $unplaced[0] ?? null;
        $this->assertNotNull($type, 'A type no test has placed yet is raced: the races run alone in a run of their own.');
        $classes = [$this->pricing->taxClass(taxed: false), $this->pricing->taxClass(taxed: false)];
        $gate = 'test.gate:lineTypeTaxClass-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [ConcurrentTaxTableChange::command($type->value, $classes[0]->key, $gate), ConcurrentTaxTableChange::command($type->value, $classes[1]->key, $gate)]);

        $this->assertSame(['set', 'set'], $responses);
        $rows = DB::table('line_type_tax_classes')->where('line_type', $type->value)->get()->all();
        $this->assertCount(1, $rows);
        $this->assertContains($rows[0]->tax_class_id, [$classes[0]->id, $classes[1]->id]);
    }
}
