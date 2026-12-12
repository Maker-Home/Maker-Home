<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Contracts\Recovery\OpenRecoveryCaseRequest;
use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryCaseLine;
use App\Services\Memberships\MembershipDays;
use App\Services\Notifications\Sequences;
use App\Services\Payments\PaymentMethods;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Opens the cases of failed payments (docs/design.md PAY-21, PAY-22, PAY-30, PAY-34, D106): the one
 * writer of a case and its lines, and the recovery part's answer to the contract {@see RecoveryCaseRepository}.
 *
 * A case is opened for one thing's unpaid lines by the follow-up of the charge that failed, or for a
 * payer with no saved method, in that follow-up's transaction, under the payer's lock, the lock the charge
 * worker already holds there. Each thing on a failed charge gets a case of its own, so dues and a service
 * are put right apart, and a failed service never touches the membership (PAY-30). A thing has one open
 * case: a later term that fails while one is open is added to it. A case opened now announces
 * `recoveryCase.opened` and starts its sequence in the same transaction, so a change rolled back opens
 * nothing, tells nobody and leaves no step. A charge that has not failed (ordered, sending, pending, a
 * charge dropped unsent, one that succeeded) opens none, and nor does a line of an invoice an import
 * brought, since nothing acts on history (MIG-23).
 */
final readonly class RecoveryCaseService implements RecoveryCaseRepository
{
    /** How long an opening waits for the payer's lock, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The follow-up's transaction. Its default connection is asked at each call.
     * @param  NamedLock  $locks  The payer's lock.
     * @param  RecoveryReader  $reader  The open case of a thing, and what its lines owe.
     * @param  HookAnnouncer  $hooks  Announces a case opened.
     * @param  Sequences  $sequences  Starts its sequence.
     * @param  MembershipDays  $days  The day it opens, in the organization's time zone.
     * @param  ClockInterface  $clock  When it opens.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private RecoveryReader $reader,
        private HookAnnouncer $hooks,
        private Sequences $sequences,
        private MembershipDays $days,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Open a case for one thing's unpaid lines, or answer the case already open for it with the lines it
     * lacked added.
     *
     * @param  OpenRecoveryCaseRequest  $opening  What the case is for.
     * @return string|Refusal The case's public id. A refusal with code `notFound` for a payer or a line not
     *                        on file, or a line that is not the thing's or not on an invoice the payer pays;
     *                        `notFailed` for a charge named that did not fail; `inChargeElsewhere` for a line
     *                        of an invoice an import brought; `nothingOwed` where none of the lines owes
     *                        anything.
     *
     * @throws \LogicException Outside a transaction.
     */
    #[\Override]
    public function open(OpenRecoveryCaseRequest $opening): string|Refusal
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A case is opened inside the transaction of the outcome it follows.');
        }
        $payer = Person::query()->where('public_id', $opening->payerPersonId)->first();
        if ($payer === null || $payer->merged_into_person_id !== null) {
            return new Refusal(RefusalCode::NotFound, 'That person was not found.', 'The payer named is not on file.');
        }
        if (! $this->locks->acquireForTransaction(PaymentMethods::personLock($payer->id), self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another write of this payer\'s money took too long.');
        }
        $charge = null;
        if ($opening->failedChargeId !== null) {
            $charge = Charge::query()->where('public_id', $opening->failedChargeId)->first();
            if ($charge === null || $charge->person_id !== $payer->id) {
                return new Refusal(RefusalCode::NotFound, 'That charge was not found.', 'The charge named is not the payer\'s.');
            }
            if ($charge->state !== PaymentsChargeState::Failed) {
                return new Refusal(RefusalCode::NotFailed, 'Only a charge that failed is followed up.', 'A charge that is ordered, under way, dropped or that succeeded opens no case.');
            }
        }
        $lines = $this->linesOf($opening, $payer);
        if ($lines instanceof Refusal) {
            return $lines;
        }
        $owed = $this->reader->owedOf($lines);
        $owing = array_values(array_filter($lines, static fn (InvoiceLine $line): bool => ($owed[$line->id] ?? 0) > 0));
        if ($owing === []) {
            return new Refusal(RefusalCode::NothingOwed, 'Nothing is owed on this, so there is nothing to follow up.', 'None of the lines owes anything.');
        }

        $open = $this->reader->openCaseFor($opening->type, $opening->forId);
        if ($open !== null) {
            if ($this->reader->payerOf($open)->id !== $payer->id) {
                return new Refusal(RefusalCode::NotFound, 'That person was not found.', 'The thing\'s open case is another payer\'s.');
            }
            $this->addLines($open, $owing);
            $this->log->info('A failed payment was added to the case already open for its thing', ['recoveryCaseId' => $open->public_id, 'lines' => count($owing)]);

            return $open->public_id;
        }

        $case = new RecoveryCase([
            'payer_person_id' => $payer->id,
            'type' => $opening->type,
            'for_record' => $opening->forId,
            'cause' => $opening->cause,
            'failed_charge_id' => $charge?->id,
            'opened_at' => $this->clock->now(),
            'opened_on' => $this->days->today(),
        ]);
        $case->save();
        $this->addLines($case, $owing);
        $this->hooks->announce(HookName::RecoveryCaseOpened, ['recoveryCaseId' => $case->public_id, 'personId' => $payer->public_id, 'type' => $opening->type->value, 'cause' => $opening->cause->value]);
        $this->sequences->start(RecoveryNotices::sequenceOf($opening->type, $opening->cause), $case->publicId());
        $this->log->info('Recovery case opened', ['recoveryCaseId' => $case->public_id, 'type' => $opening->type->value, 'cause' => $opening->cause->value, 'lines' => count($owing)]);

        return $case->public_id;
    }

    /**
     * The open case of one thing, if there is one.
     *
     * @param  InvoiceLineType  $type  The type of the thing's lines.
     * @param  string  $forId  The public id of the thing.
     */
    #[\Override]
    public function findOpenCase(InvoiceLineType $type, string $forId): ?string
    {
        return $this->reader->openCaseFor($type, $forId)?->public_id;
    }

    /**
     * The lines an opening names, each the thing's and on an invoice the payer pays that no import brought.
     *
     * @param  OpenRecoveryCaseRequest  $opening  The opening.
     * @param  Person  $payer  The payer.
     * @return list<InvoiceLine>|Refusal
     */
    private function linesOf(OpenRecoveryCaseRequest $opening, Person $payer): array|Refusal
    {
        $lines = InvoiceLine::query()->whereIn('public_id', $opening->lineIds)->orderBy('id')->get();
        if ($lines->count() !== count(array_unique($opening->lineIds))) {
            return new Refusal(RefusalCode::NotFound, 'That line was not found.', 'A line named is not on file.');
        }
        $invoices = Invoice::query()->whereIn('id', $lines->pluck('invoice_id')->all())->get()->keyBy('id');
        foreach ($lines as $line) {
            $invoice = $invoices->get($line->invoice_id);
            if (! $invoice instanceof Invoice || ! in_array($payer->id, [$invoice->payer_person_id, $invoice->presentPayerKey()], true) || $line->type !== $opening->type || $line->for_record !== $opening->forId) {
                return new Refusal(RefusalCode::NotFound, 'That line was not found.', 'A line named is not the thing\'s, or not on an invoice the payer pays.');
            }
            if ($invoice->brought_by_import) {
                return new Refusal(RefusalCode::InChargeElsewhere, 'This was billed by another system, so it is not followed up here.', 'A line of an invoice an import brought opens no case (MIG-23).');
            }
        }

        return array_values($lines->all());
    }

    /**
     * Add the lines a case lacks.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  list<InvoiceLine>  $lines  The lines.
     */
    private function addLines(RecoveryCase $case, array $lines): void
    {
        $has = array_map(static fn (mixed $key): int => is_numeric($key) ? (int) $key : 0, RecoveryCaseLine::query()->where('recovery_case_id', $case->id)->pluck('invoice_line_id')->all());
        foreach ($lines as $line) {
            if (! in_array($line->id, $has, true)) {
                (new RecoveryCaseLine(['recovery_case_id' => $case->id, 'invoice_line_id' => $line->id, 'added_at' => $this->clock->now()]))->save();
            }
        }
    }
}
