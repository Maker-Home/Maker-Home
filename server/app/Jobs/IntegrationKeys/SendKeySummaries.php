<?php

declare(strict_types=1);

namespace App\Jobs\IntegrationKeys;

use App\Contracts\ActorContext;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\CredentialKind;
use App\Services\IntegrationKeys\KeySummaries;
use App\Support\Audit\Actor;
use Psr\Log\LoggerInterface;

/**
 * Sends the system admins the summary of the integration keys made and replaced on the organization's
 * day before (docs/design.md SEC-28, R72), once a day from a decent hour ({@see KeySummaries}). The
 * integration keys part's service provider schedules it every hour, so a run that could not reach an admin
 * is followed by another the same day; it carries no data and decides nothing. It is not a queued job: the
 * scheduler runs it in the tick, as the system.
 */
final readonly class SendKeySummaries
{
    /** What the run is recorded as caused by, in the audit trail of the messages it writes. */
    public const string CAUSE = 'integrationKeys.sendKeySummaries';

    /**
     * Send.
     *
     * @param  KeySummaries  $summaries  Sends them.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: the job acts as the system, with its key as the cause.
     */
    public function handle(KeySummaries $summaries, LoggerInterface $log, ActorContext $actors): void
    {
        $handed = $actors->actingAs(new Actor(origin: ActorOrigin::Job, kind: ActorKind::System, credentialKind: CredentialKind::None, requestId: null, cause: self::CAUSE), static fn (): int => $summaries->send());
        if ($handed > 0) {
            $log->info('The summary of integration keys made and replaced was handed to the system admins', ['admins' => $handed]);
        }
    }
}
