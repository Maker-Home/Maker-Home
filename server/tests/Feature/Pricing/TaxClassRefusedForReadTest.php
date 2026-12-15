<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Catalogue\Permission;
use App\Models\Programs\Program;
use App\Services\Pricing\PricingQuotes;
use App\Services\Programs\Programs;
use Database\Fixtures\PricingFixture;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registrations\WalkInsTestCase;

/**
 * A keeper of the tax table setting a line of a program apart (docs/design.md SEC-10, PAY-67): the caller is
 * judged first, so a retired program that the program's read does not give them is refused for the
 * permission that read asks, before the record is locked, and nothing is written; an id that names no
 * program is answered not found to that same keeper, who holds the operation's permission for every record;
 * and one who holds the read's permission is answered the record.
 */
final class TaxClassRefusedForReadTest extends WalkInsTestCase
{
    private PricingFixture $pricing;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->swap(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        $this->pricing = $this->app->make(PricingFixture::class);
    }

    public function test_a_keeper_is_refused_a_record_the_read_does_not_give_them_for_its_permission_and_answered_not_found_for_none(): void
    {
        $programs = $this->app->make(Programs::class);
        $retiredProgram = $programs->record($this->ground->twoPriceProgram($this->money(3000), $this->money(4500), $this->money(800))->id);
        $this->assertInstanceOf(Program::class, $retiredProgram);
        $programs->retire($retiredProgram);
        $class = $this->pricing->taxClass(taxed: false);
        [, $treasurer] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $entries = $this->auditEntries();

        $this->callOperationFromRead('PUT', '/api/v1/programs/'.$retiredProgram->public_id.'/lineTypes/classSeat/taxClass', ['taxClassKey' => $class->key], $treasurer)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsProgramView->value);
        $this->callOperationFromRead('PUT', '/api/v1/programs/'.$this->unknownId()->value.'/lineTypes/classSeat/taxClass', ['taxClassKey' => $class->key], $treasurer)
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertSame($entries, $this->auditEntries());
        $this->assertNull(DB::table('pricing_levels')->where('program_id', $retiredProgram->id)->value('seat_tax_class_key'));
    }

    public function test_a_keeper_who_reads_every_program_sets_a_retired_program_s_line(): void
    {
        $programs = $this->app->make(Programs::class);
        $retiredProgram = $programs->record($this->ground->twoPriceProgram($this->money(3000), $this->money(4500), $this->money(800))->id);
        $this->assertInstanceOf(Program::class, $retiredProgram);
        $programs->retire($retiredProgram);
        $class = $this->pricing->taxClass(taxed: false);
        [, $reader] = $this->signedIn([Permission::MoneyTaxClassEdit, Permission::EventsProgramView]);

        $this->callOperationFromRead('PUT', '/api/v1/programs/'.$retiredProgram->public_id.'/lineTypes/classSeat/taxClass', ['taxClassKey' => $class->key], $reader)->assertStatus(200);

        $this->assertSame($class->key, DB::table('pricing_levels')->where('program_id', $retiredProgram->id)->value('seat_tax_class_key'));
    }
}
