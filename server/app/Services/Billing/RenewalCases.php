<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Recovery\OpenRecoveryCaseRequest;
use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Payments\PaymentsDropReason;
use App\Enums\Recovery\RecoveryCause;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\CreditFirstCharges;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Payments\ChargeOrder;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * The cases a renewal opens (docs/design.md PAY-8, PAY-34, D106; decision 32 of the plan): when a
 * renewal's charge fails, each thing on it gets a case of its own, the membership and each service, with
 * the reason the charge failed; when there was nothing to charge, because the payer has no saved method
 * that can be charged now, each thing invoiced gets one with that cause. It is the follow-up of the
 * renewal's charges ({@see ChargeFollowUps}), told in the transaction that records the outcome: a charge
 * that succeeded opens none. One dropped unsent because its method ended, a line owes less or an invoice
 * passed to a household's new payer is ordered again once, at once, for what still owes, on the saved
 * method now of whoever pays each line now, so a payer with a good card is sent no message of a failure
 * and a former payer's card is never charged for what passed to the new payer (MEM-2); where it cannot
 * be, each thing gets a case, of whoever pays it now, as with no saved method. The order made again spends
 * the payer's credit first, by the rule every charge spends it by ({@see CreditFirstCharges}): where the credit
 * pays the lines, nothing is charged and no case opens.
 * One dropped for any other reason opens none and is not ordered again: past its life, billed elsewhere,
 * its term ended, or given way to the payer's own payment. Opening only records, through
 * {@see RecoveryCaseRepository}; where the cases cannot be opened now the refusal is logged and the outcome stands.
 */
final readonly class RenewalCases
{
    /** What is added to the origin key of a renewal's charge ordered again, so it is ordered again once. */
    public const string AGAIN = ':again';

    /** Why a dropped renewal's charge is ordered again: nothing failed, and the lines still owe. */
    private const array ORDERED_AGAIN = [PaymentsDropReason::MethodEnded->value, PaymentsDropReason::OwesLess->value, PaymentsDropReason::PayerChanged->value];

    /**
     * @param  RecoveryCaseRepository  $cases  Opens each case.
     * @param  CreditFirstCharges  $charges  Orders a dropped charge again, the payer's credit spent first.
     * @param  LedgerReader  $ledger  What each line still owes.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private RecoveryCaseRepository $cases,
        private CreditFirstCharges $charges,
        private LedgerReader $ledger,
        private LoggerInterface $log,
    ) {}

    /**
     * What follows a renewal's charge settled: a case for each thing on it, where it failed; where it was
     * dropped unsent because its method ended or a line owes less, the order made again.
     *
     * @param  Charge  $charge  The charge, succeeded, failed or dropped.
     */
    public function told(Charge $charge): void
    {
        if ($charge->origin !== PaymentsChargeOrigin::Renewal) {
            return;
        }
        if ($charge->state === PaymentsChargeState::Dropped && in_array($charge->detail, self::ORDERED_AGAIN, true)) {
            $this->orderAgain($charge);

            return;
        }
        if ($charge->state !== PaymentsChargeState::Failed || $charge->failure_reason === null) {
            return;
        }
        $this->open($this->payerOf($charge), $this->linesOf($charge), RecoveryCause::ofFailure($charge->failure_reason), $charge->public_id);
    }

    /**
     * Order a renewal's charge dropped unsent again, once, at once, for what its lines still owe, on the
     * saved method now of whoever pays them now: one order for each such payer, under the charge's origin
     * key with {@see AGAIN} added, and the public id of the payer before it where that is not the charge's
     * own. One ordered again already is not ordered a third time; nothing owed ends it; any other refusal,
     * and one ordered again that was dropped too, opens a case for each thing as with no saved method.
     *
     * @param  Charge  $charge  The charge, dropped because its method ended, a line owes less or an invoice passed to another payer.
     */
    private function orderAgain(Charge $charge): void
    {
        $owed = $this->ledger->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $this->linesOf($charge)));
        $owing = array_values(array_filter($this->linesOf($charge), static fn (InvoiceLine $line): bool => isset($owed[$line->id]) && $owed[$line->id]->owed() > 0));
        if ($owing === []) {
            return;
        }
        $key = (string) $charge->origin_key;
        $orderedAgain = str_ends_with($key, self::AGAIN);
        if (! $orderedAgain) {
            // Each payer's ledger lock, as who pays the lines reads now, before the households' rows that say it.
            foreach ($this->payersNow($owing) as $payerKey => $payerLines) {
                $payerNow = Person::query()->whereKey($payerKey)->first();
                if ($payerNow !== null) {
                    $this->charges->toApply($payerNow, $payerLines);
                }
            }
        }
        foreach ($this->byPayer($owing) as ['payer' => $payer, 'lines' => $lines]) {
            if ($orderedAgain) {
                $this->noSavedMethod($payer, $lines);

                continue;
            }
            $againKey = ($payer->id === $charge->person_id ? $key : $key.':'.$payer->public_id).self::AGAIN;
            $again = $this->charges->charge(new ChargeOrder($payer, $lines, PaymentsChargeOrigin::Renewal, $charge->description, false, $againKey));
            if ($again instanceof Refusal) {
                if ($again->code !== RefusalCode::NothingOwed) {
                    $this->noSavedMethod($payer, $lines);
                }

                continue;
            }
            if ($again->charge === null) {
                $this->log->info('A renewal\'s charge dropped unsent was paid from the payer\'s credit', ['chargeId' => $charge->public_id, 'credit' => $again->creditApplied]);

                continue;
            }
            $this->log->info('A renewal\'s charge dropped unsent was ordered again', ['chargeId' => $charge->public_id, 'againId' => $again->charge->public_id, 'credit' => $again->creditApplied]);
        }
    }

    /**
     * Some lines grouped by who pays each as read now, without a lock, so each payer's ledger lock is taken
     * before the households' rows ({@see byPayer()}).
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     * @return array<int, list<InvoiceLine>> By each payer's row key, in key order.
     */
    private function payersNow(array $lines): array
    {
        $invoices = Invoice::query()->whereIn('id', array_map(static fn (InvoiceLine $line): int => $line->invoice_id, $lines))->get()->keyBy('id');
        $groups = [];
        foreach ($lines as $line) {
            $invoice = $invoices->get($line->invoice_id);
            if ($invoice instanceof Invoice) {
                $groups[$invoice->presentPayerKey()][] = $line;
            }
        }
        ksort($groups);

        return $groups;
    }

    /**
     * Some lines grouped by who pays each now ({@see LedgerReader::lockedPayerKey()}), the payers in the
     * order their lines come.
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     * @return list<array{payer: Person, lines: list<InvoiceLine>}>
     *
     * @throws \LogicException When a payer is not on file, which a payer never leaves.
     */
    private function byPayer(array $lines): array
    {
        $invoices = Invoice::query()->whereIn('id', array_map(static fn (InvoiceLine $line): int => $line->invoice_id, $lines))->orderBy('id')->get();
        $payerOf = [];
        foreach ($invoices as $invoice) {
            $payerOf[$invoice->id] = $this->ledger->lockedPayerKey($invoice);
        }
        $groups = [];
        foreach ($lines as $line) {
            $payerKey = $payerOf[$line->invoice_id] ?? throw new \LogicException('A line is always on an invoice.');
            $groups[$payerKey]['lines'][] = $line;
        }
        $payers = Person::query()->whereIn('id', array_keys($groups))->get()->keyBy('id');
        $answer = [];
        foreach ($groups as $payerKey => $group) {
            $answer[] = ['payer' => $payers->get($payerKey) ?? throw new \LogicException('A payer is always on file.'), 'lines' => $group['lines']];
        }

        return $answer;
    }

    /**
     * The lines a charge pays, in their order.
     *
     * @param  Charge  $charge  The charge.
     * @return list<InvoiceLine>
     */
    private function linesOf(Charge $charge): array
    {
        return array_values(InvoiceLine::query()->whereIn('id', ChargeLine::query()->where('charge_id', $charge->id)->select('invoice_line_id'))->orderBy('id')->get()->all());
    }

    /**
     * Who a charge is of.
     *
     * @param  Charge  $charge  The charge.
     *
     * @throws \LogicException When its payer is not on file, which a payer never leaves.
     */
    private function payerOf(Charge $charge): Person
    {
        return Person::query()->whereKey($charge->person_id)->first() ?? throw new \LogicException('A charge\'s payer is always on file.');
    }

    /**
     * Open a case for each thing of some lines invoiced to a payer with no saved method to charge.
     *
     * @param  Person  $payer  The payer.
     * @param  list<InvoiceLine>  $lines  The lines left unpaid.
     */
    public function noSavedMethod(Person $payer, array $lines): void
    {
        $this->open($payer, $lines, RecoveryCause::NoSavedMethod, null);
    }

    /**
     * Open one case for each thing the lines are for.
     *
     * @param  Person  $payer  The payer.
     * @param  list<InvoiceLine>  $lines  The lines.
     * @param  RecoveryCause  $cause  Why they were not paid.
     * @param  ?string  $chargeId  The public id of the charge that failed; null for none.
     */
    private function open(Person $payer, array $lines, RecoveryCause $cause, ?string $chargeId): void
    {
        $things = [];
        foreach ($lines as $line) {
            $things[$line->type->value.' '.$line->for_record][] = $line;
        }
        foreach ($things as $thingLines) {
            $first = $thingLines[0];
            $opened = $this->cases->open(new OpenRecoveryCaseRequest(
                $first->type,
                $first->for_record,
                $payer->public_id,
                array_map(static fn (InvoiceLine $line): string => $line->public_id, $thingLines),
                $cause,
                $chargeId,
            ));
            if ($opened instanceof Refusal) {
                $this->log->warning('A case of a failed renewal could not be opened', ['payerPersonId' => $payer->public_id, 'type' => $first->type->value, 'forId' => $first->for_record, 'chargeId' => $chargeId, 'code' => $opened->code->value]);

                continue;
            }
            $this->log->info('A case of a failed renewal was opened', ['payerPersonId' => $payer->public_id, 'type' => $first->type->value, 'forId' => $first->for_record, 'caseId' => $opened, 'cause' => $cause->value]);
        }
    }
}
