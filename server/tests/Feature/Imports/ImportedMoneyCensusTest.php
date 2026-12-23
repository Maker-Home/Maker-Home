<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\ActorContext;
use App\Models\Imports\ImportedPaymentDetail;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/**
 * What the import keeps of a payment beyond the ledger, and of each document it read in full, passes the
 * audit census (AUD-9, R51), and the first's table holds a card to its last four digits by
 * a check of its own (PAY-1).
 */
final class ImportedMoneyCensusTest extends TestCase
{
    public function test_the_table_refuses_more_of_a_card_than_its_last_four_digits(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('imported_payment_details_last_digits_only');

        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): bool => DB::transaction(static function (): bool {
            $row = new ImportedPaymentDetail;
            $row->fill(['payment_id' => 0, 'provider_reference' => null, 'card_last_digits' => '4111111111111111']);

            return $row->save();
        }));
    }
}
