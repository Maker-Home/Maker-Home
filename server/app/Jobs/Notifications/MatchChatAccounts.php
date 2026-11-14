<?php

declare(strict_types=1);

namespace App\Jobs\Notifications;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\CredentialKind;
use App\Services\Notifications\ChatAccountMatches;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Finds the chat accounts of people who have none, by their match address (docs/design.md SLK-2, D149,
 * R206): a bounded number of people each run, kept under the outside system's rate for its lookup, in
 * turn, with what one run does not reach carried to the next ({@see ChatAccountMatches}). It decides
 * nothing derived: a tie is a contact point, which an admin can also make by hand. Safe to run twice: an
 * account tied is not asked about again. The notifications part's service provider schedules it every
 * ten minutes; it takes no parameters, so a person may also schedule it, or run it by hand. It is not a
 * queued job: the scheduler runs it in the tick, and the bounds on a run's calls and its time keep that
 * short. A run started while another is at work, by the schedule, a person's row or by hand, finds the
 * first's lock and asks nobody.
 */
final readonly class MatchChatAccounts implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'notifications.matchChatAccounts';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Finds the chat accounts of people who have none by their sign-in address or the address an import brought, a bounded number each run.';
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
     * Ask about the next people in turn.
     *
     * @param  ChatAccountMatches  $matches  Asks the transports.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(ChatAccountMatches $matches, LoggerInterface $log, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, kind: ActorKind::System, credentialKind: CredentialKind::None, requestId: null, cause: self::key()), static function () use ($matches, $log): bool {
                self::match($matches, $log);

                return true;
            });

            return;
        }
        self::match($matches, $log);
    }

    /**
     * Ask, as whoever is acting.
     *
     * @param  ChatAccountMatches  $matches  Asks the transports.
     * @param  LoggerInterface  $log  The log.
     */
    private static function match(ChatAccountMatches $matches, LoggerInterface $log): void
    {
        $asked = $matches->matchSome();
        if ($asked !== null) {
            $log->info('People asked about at the chat transports that find accounts', ['people' => $asked]);
        }
    }
}
