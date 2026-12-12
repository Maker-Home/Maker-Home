<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Contracts\Recovery\OpenRecoveryCaseRequest;
use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Recovery\RecoveryCause;
use App\Models\Ledger\InvoiceLine;
use App\Services\Ledger\LedgerReader;
use App\Services\Notifications\Sequences;
use App\Services\Notifications\SequenceStepSends;
use App\Services\Recovery\RecoveryNotices;
use App\Support\Notifications\NotificationSequences;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;

/**
 * Where recovery meets the sequences of notifications (docs/design.md PAY-22, PAY-23, NTF-4): a case's
 * sequence is started in the transaction that opens the case, so a case rolled back starts none and a
 * start outside any transaction is refused; and every sequence recovery declares has default steps that
 * pass the check the application makes as it starts.
 */
final class RecoverySequencesJoinTest extends RecoveryTestCase
{
    public function test_a_case_s_sequence_starts_inside_the_transaction_that_opens_it(): void
    {
        $payer = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'neverWorks');
        $lines = $this->app->make(LedgerReader::class)->linesOf($invoice);
        $opening = new OpenRecoveryCaseRequest($lines[0]->type, $lines[0]->for_record, $payer->public_id, array_map(static fn (InvoiceLine $line): string => $line->public_id, $lines), RecoveryCause::ofFailure($charge->failure_reason ?? throw new \LogicException('The charge failed with a reason.')), $charge->public_id);
        $sends = $this->app->make(SequenceStepSends::class);
        $sequence = RecoveryNotices::sequenceOf(InvoiceLineType::ItemTerm);
        $opened = '';
        $inside = [];

        try {
            DB::transaction(function () use ($opening, $sends, $sequence, &$opened, &$inside): void {
                $caseId = $this->app->make(RecoveryCaseRepository::class)->open($opening);
                $this->assertIsString($caseId);
                $opened = $caseId;
                $inside = $sends->statesOf($sequence, $caseId);

                throw new \RuntimeException('The opening is rolled back.');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(['waiting'], $inside, 'Inside the transaction that opened it, the case\'s sequence has started.');
        $this->assertSame([], $sends->statesOf($sequence, $opened), 'Rolled back with the case.');
        $caseId = PublicId::fromText($opened);
        $this->assertInstanceOf(PublicId::class, $caseId);
        $this->expectException(\LogicException::class);
        $this->app->make(Sequences::class)->start($sequence, $caseId);
    }

    public function test_every_sequence_recovery_declares_has_default_steps_that_pass_the_check_at_boot(): void
    {
        $declared = $this->app->make(NotificationSequences::class);

        foreach (RecoveryNotices::sequences() as $sequence) {
            $found = $declared->find($sequence->key);
            $this->assertNotNull($found, "The sequence {$sequence->key} is declared.");
            $this->assertEquals($sequence->defaultSetting(), $found->defaultSetting());
            $this->assertNull($declared->problem($found->defaultSetting()), "The default steps of {$sequence->key} pass the check.");
        }
        $this->assertSame([], $declared->defaultProblems(), 'The check the application makes as it starts finds nothing.');
    }
}
