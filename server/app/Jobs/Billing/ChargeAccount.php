<?php

declare(strict_types=1);

namespace App\Jobs\Billing;

use App\Contracts\People\PersonRepository;
use App\Jobs\JobQueue\QueuedJob;
use App\Services\Billing\BillingSchedule;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * Bills one payer for one day (docs/design.md PAY-6, PAY-7, PAY-33; decision 31 of the plan): raises the
 * invoice for what fell due and orders its charge, through the billing schedule. Pushed by
 * {@see ChargeDueAccounts}; run twice, it raises one invoice and orders one charge.
 */
final class ChargeAccount extends QueuedJob
{
    /**
     * @param  string  $payerPersonId  The payer's public id.
     * @param  string  $onDay  The day billed, `Y-m-d`.
     */
    public function __construct(
        public readonly string $payerPersonId,
        public readonly string $onDay,
    ) {}

    /**
     * Bill the account.
     *
     * @param  BillingSchedule  $schedule  Bills it.
     * @param  PersonRepository  $people  The payer.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(BillingSchedule $schedule, PersonRepository $people, LoggerInterface $log): void
    {
        $payer = $people->find($this->payerPersonId);
        if ($payer === null) {
            $log->warning('An account due was not billed: its payer is not on file', ['payerPersonId' => $this->payerPersonId, 'onDay' => $this->onDay]);

            return;
        }
        $run = $schedule->run($payer, $this->onDay);
        if ($run instanceof Refusal) {
            $log->info('An account due was not billed', ['payerPersonId' => $this->payerPersonId, 'onDay' => $this->onDay, 'code' => $run->code->value]);
        }
    }
}
