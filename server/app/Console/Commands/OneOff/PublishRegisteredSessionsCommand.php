<?php

declare(strict_types=1);

namespace App\Console\Commands\OneOff;

use App\Console\OneOffCommand;
use App\Console\OneOffRun;
use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\Sessions\Session;
use App\Services\Imports\SessionImport;
use App\Support\Audit\Actor;
use App\Support\Refusal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Contracts\Container\Container;

/**
 * Publishes each class an import brought as a draft that people registered for at the source (docs/design.md
 * MIG-6, EVT-18): an import now publishes such a class as the source shows it, whether or not one of its hosts
 * is on its program's list of instructors, and one brought before that rule stays a draft until this is run.
 * It is run by a person, once, after the import.
 *
 * Which classes: each linked to a source's event, not canceled, not private and not published, that nobody is
 * named to teach and that holds a registration not canceled ({@see SessionImport::registeredDrafts()}); a class
 * the source shows to its admins alone cannot be told apart here, so one that nobody teaches is published too. Each is
 * published as a run publishes it ({@see SessionImport::publishRegistered()}), over or not, acting as the
 * import, so the audit trail records it as the import's own change, made for the person named, and nothing
 * is announced (MIG-22); a class still to come tells the people waiting on its program, as a run does. One the
 * sessions part refuses, as one whose program lacks a price, is left a draft and printed with the refusal's
 * words, and the others are published. A second run finds nothing to publish. Nothing is read from a source.
 *
 * It prints a table of the classes, by name, start and id, and ends with the count.
 *
 *     mh oneoff publish-registered-sessions
 *         What would be published
 *     mh oneoff publish-registered-sessions --dry-run=no --for=<person id>
 *         Publish them
 */
#[Signature('mh:oneoff:publish-registered-sessions')]
#[Description('Publish each class an import brought as a draft that people registered for at the source')]
final class PublishRegisteredSessionsCommand extends OneOffCommand
{
    /** What the audit trail names as the cause of the writes. */
    public const string CAUSE = 'oneoff.publishRegisteredSessions';

    /**
     * Artisan makes every command when it starts, before a run is asked for, and the sessions part's
     * services need the master key, so they are made when the script runs, as
     * {@see AskReviewsOfImportedProgramsCommand} makes its own.
     *
     * @param  Container  $container  Makes the services the run uses.
     */
    public function __construct(private readonly Container $container)
    {
        parent::__construct();
    }

    /**
     * Find the drafts and, when told to, publish them.
     *
     * @param  OneOffRun  $run  The run.
     */
    #[\Override]
    protected function perform(OneOffRun $run): int
    {
        $import = $this->container->make(SessionImport::class);
        $drafts = $import->registeredDrafts();
        $rows = array_map(static fn (array $draft): array => [$draft['program'], $draft['session']->starts_at->toDateString(), $draft['session']->public_id], $drafts);
        if (! $this->confirmChanges($run, ['Class', 'Starts', 'Id'], $rows)) {
            $this->countLine(count($drafts), true);

            return self::SUCCESS;
        }

        $actor = new Actor(
            origin: ActorOrigin::Import,
            type: ActorType::System,
            credentialType: CredentialType::None,
            requestId: null,
            forPersonId: $run->forPerson?->value,
            cause: self::CAUSE,
        );
        $published = 0;
        $refused = 0;
        foreach (array_column($drafts, 'session') as $session) {
            $done = $this->container->make(ActorContext::class)->actingAs($actor, static fn (): Session|Refusal => $import->publishRegistered($session));
            if ($done instanceof Refusal) {
                $this->error("Not published {$session->public_id}: ".$done->message);
                $refused++;

                continue;
            }
            $published++;
        }
        $this->countLine($published, false);
        if ($refused > 0) {
            $this->error("Not published {$refused}, each left a draft as it was.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Print the count of the run.
     *
     * @param  int  $published  How many classes are, or would be, published.
     * @param  bool  $wouldBe  Whether nothing was written, so the count is of what would be.
     */
    private function countLine(int $published, bool $wouldBe): void
    {
        $this->info(($wouldBe ? 'To publish ' : 'Published ').$published.'.');
    }
}
