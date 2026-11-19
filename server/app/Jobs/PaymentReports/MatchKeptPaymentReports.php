<?php

declare(strict_types=1);

namespace App\Jobs\PaymentReports;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\PaymentReports\PaymentReportTaker;
use App\Support\Audit\Actor;

/**
 * Every ten minutes, takes again each report a payment company sent that matched no charge when it came
 * (docs/design.md INT-16): a report that now matches is taken as it would have been, and is no longer
 * kept. It calls no plugin: a charge it matches is handed to the charge worker by its own job. The payment
 * reports part's service provider schedules it.
 */
final readonly class MatchKeptPaymentReports
{
    /**
     * Take the kept reports again.
     *
     * @param  PaymentReportTaker  $taker  Matches each and takes it.
     * @param  ActorContext  $actors  Who acts: the built-in schedule sets nobody, and the job then acts as the
     *                                system, with its key, the class's name, as the cause.
     */
    public function handle(PaymentReportTaker $taker, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::class), static fn (): int => $taker->takeKeptAgain());

            return;
        }
        $taker->takeKeptAgain();
    }
}
