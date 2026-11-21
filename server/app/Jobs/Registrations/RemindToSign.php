<?php

declare(strict_types=1);

namespace App\Jobs\Registrations;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Registrations\SignReminders;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Every ten minutes, reminds each person registered for an event whose first meeting starts within the
 * seconds the setting `eventSignReminderSeconds` gives, who has something still to sign, of what is left,
 * with the links to sign it (docs/design.md AGR-5, NTF-4): the person themself, or, while they are under
 * 18, each of their guardians of today, and nobody else. It goes once for a registration and the start of
 * its first meeting, while the setting `eventSignRemindersEnabled` is on; while it is off a run reads
 * nobody and sends nothing ({@see SignReminders}). It decides nothing derived and stores nothing: who is
 * reminded is worked out at each run, and the notifier sends nothing twice for one origin, so it is safe to
 * run twice, and a run after a gap reminds whoever is due then. It is not a queued job: the scheduler runs
 * it in the tick, and a reminder a transport could not take now is handed over again by the next run. The
 * registrations part's service provider schedules it; it takes no parameters, so a person may also
 * schedule it.
 */
final readonly class RemindToSign implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'registrations.remindToSign';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Reminds each person registered for an event starting within the seconds the setting eventSignReminderSeconds gives, who has something still to sign, once, while eventSignRemindersEnabled is on.';
    }

    /**
     * It takes none.
     *
     * @return list<JobParameter>
     */
    #[\Override]
    public static function parameters(): array
    {
        return [];
    }

    /**
     * The job.
     *
     * @param  JobArguments  $arguments  None.
     */
    #[\Override]
    public static function fromArguments(JobArguments $arguments): self
    {
        return new self;
    }

    /**
     * Remind.
     *
     * @param  SignReminders  $reminders  Finds and reminds whoever is due.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(SignReminders $reminders, LoggerInterface $log, ActorContext $actors): void
    {
        $reminded = $actors->current() === null
            ? $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static fn (): int => $reminders->remind())
            : $reminders->remind();
        if ($reminded > 0) {
            $log->info('Registrations reminded of what is still to sign', ['reminded' => $reminded]);
        }
    }
}
