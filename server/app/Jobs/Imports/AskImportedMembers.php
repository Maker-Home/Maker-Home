<?php

declare(strict_types=1);

namespace App\Jobs\Imports;

use App\Contracts\Scheduling\SchedulableJob;
use App\Services\Imports\ImportedMembersAsked;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Every day, asks each member brought by the import for the agreements not on file and the ID check that
 * the areas at the top list, with reminders the setting `importedMembersReminderDays` apart, up to the setting
 * `importedMembersReminderCount` of each (docs/design.md MIG-24, MEM-18), once an admin turns the setting
 * `importedMembersAskingEnabled` on; until then it does nothing. It decides nothing derived: who
 * lacks what, and who is a member, is worked out at each run, and nobody is refused anything by it. Safe
 * to run twice. The imports part's service provider schedules it daily; it takes no parameters, so a
 * person may also schedule it.
 */
final readonly class AskImportedMembers implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'imports.askImportedMembers';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Asks each member brought by the import for the agreements not on file and the ID check that the areas at the top list, with reminders.';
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
     * Ask.
     *
     * @param  ImportedMembersAsked  $asked  Finds and sends what is due.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(ImportedMembersAsked $asked, LoggerInterface $log): void
    {
        $sent = $asked->ask();
        if ($sent > 0) {
            $log->info('Members brought by the import asked for what they lack', ['sent' => $sent]);
        }
    }
}
