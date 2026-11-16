<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Recovery\RecoveryCases;
use App\Contracts\Recovery\RecoveryOpening;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Recovery\RecoveryCause;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\People\Person;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * The cases a renewal opens (docs/design.md PAY-8, PAY-34, D106; decision 32 of the plan): when a
 * renewal's charge fails, each thing on it gets a case of its own, the membership and each service, with
 * the reason the charge failed; when there was nothing to charge, because the payer has no saved method
 * that can be charged now, each thing invoiced gets one with that cause. It is the follow-up of the
 * renewal's charges ({@see ChargeFollowUps}), told in the transaction that records the outcome: a charge
 * that succeeded opens none, nor one dropped, since nothing was taken and nothing failed. Opening only
 * records, through {@see RecoveryCases}; where the cases cannot be opened now the refusal is logged and
 * the outcome stands.
 */
final readonly class RenewalCases
{
    /**
     * @param  RecoveryCases  $cases  Opens each case.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private RecoveryCases $cases,
        private LoggerInterface $log,
    ) {}

    /**
     * What follows a renewal's charge settled: a case for each thing on it, where it failed.
     *
     * @param  Charge  $charge  The charge, succeeded, failed or dropped.
     */
    public function told(Charge $charge): void
    {
        if ($charge->origin !== PaymentsChargeOrigin::Renewal || $charge->state !== PaymentsChargeState::Failed || $charge->failure_reason === null) {
            return;
        }
        $lines = array_values(InvoiceLine::query()->whereIn('id', ChargeLine::query()->where('charge_id', $charge->id)->select('invoice_line_id'))->orderBy('id')->get()->all());
        $payer = Person::query()->whereKey($charge->person_id)->first();
        if ($payer === null) {
            throw new \LogicException('A charge\'s payer is always on file.');
        }
        $this->open($payer, $lines, RecoveryCause::ofFailure($charge->failure_reason), $charge->public_id);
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
            $opened = $this->cases->open(new RecoveryOpening(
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
