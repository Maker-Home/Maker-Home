<?php

declare(strict_types=1);

namespace App\Http\Resources\Imports;

use App\Contracts\Includes\RecordIncludeName;
use App\Enums\Imports\ImportRunInclude;
use App\Enums\Imports\ImportRunState;
use App\Enums\Imports\ImportRunType;
use App\Http\Resources\Reference;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\References;
use App\Support\Imports\ImportRunView;
use App\Support\Includes\Included;
use App\Support\PublicId;

/**
 * One run of an import, as the API gives it (MIG-3, MIG-6). Its comparison with its source is an include of the
 * read of the run.
 *
 * The people it names, the one it brought up to date and the one who started it, are given as every
 * mention of a person is (SEC-10): to a person signed in and an integration key, and null for a caller not
 * signed in.
 */
#[Example(['id' => 'Bs5kD8tL', 'pluginId' => 'Pm3xR7cV', 'dryRun' => false, 'personId' => null, 'state' => 'finished', 'startedByPersonId' => null, 'startedAt' => '2030-05-04T06:00:00Z', 'finishedAt' => '2030-05-04T06:03:12Z', 'unplacedCount' => 0, 'possibleDuplicateCount' => 2, 'failure' => null, 'madeCount' => 3, 'changedCount' => 41, 'unchangedCount' => 968, 'refusedCount' => 0, 'settledCount' => 0, 'type' => 'incremental', 'changedSince' => '2030-05-03T06:00:00Z'])]
final readonly class ImportRun
{
    /**
     * @param  PublicId  $id  The run's id.
     * @param  PublicId  $pluginId  The import source.
     * @param  bool  $dryRun  Whether nothing was written.
     * @param  ?PublicId  $personId  Set where the run brought one person up to date (MIG-29), and the caller is given a mention of them.
     * @param  ImportRunState  $state  Where the run is.
     * @param  ?PublicId  $startedByPersonId  Who started it. Null for a run on a schedule, and where the caller is not signed in.
     * @param  ?\DateTimeInterface  $startedAt  When it started running; null while it waits.
     * @param  ?\DateTimeInterface  $finishedAt  When it ended; null until it does.
     * @param  int  $unplacedCount  How many records the run could not place. Derived.
     * @param  int  $possibleDuplicateCount  How many people it brought in look like someone already on record (MEM-14). Derived.
     * @param  ?string  $failure  Why the run failed, for an admin; it names no person. Null unless it failed.
     * @param  int  $madeCount  How many records it made, or a dry run would make.
     * @param  int  $changedCount  How many records it changed, or a dry run would change.
     * @param  int  $unchangedCount  How many records it found as the source has them.
     * @param  int  $refusedCount  How many records it was refused writing, such as a person who signs in here or a membership this system bills.
     * @param  int  $settledCount  How many of the people's records it could not place an admin has since linked to a person by hand. Derived.
     * @param  ?Reference  $startedByIntegrationKey  The integration key that started it, where a key did; null where a person did, and for a run on a schedule.
     * @param  ImportRunType  $type  Whether the run read the whole source, `full`, or what changed since a moment, `incremental`. A run for one person is a full run of that person.
     * @param  ?\DateTimeInterface  $changedSince  The moment an incremental run read changes since. Null for a full run.
     * @param  ?array<string, object>  $included  Each include asked for and given, under its name: the first page of its list, in that list's own answer (API-25). Given only by a read that sent `include`, and empty where none was given.
     * @param  ?list<ImportRunInclude>  $includable  Every include this caller may be given for this run, asked for or not, one that waits among them (API-25). Given only by a read that sent `include`.
     * @param  ?list<ImportRunInclude>  $includeWaiting  The includes asked for that are held back until the caller confirms it is them (API-25, SEC-59). Given only by a read that sent `include`.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $pluginId,
        public bool $dryRun,
        public ?PublicId $personId,
        public ImportRunState $state,
        public ?PublicId $startedByPersonId,
        public ?\DateTimeInterface $startedAt,
        public ?\DateTimeInterface $finishedAt,
        #[Derived] public int $unplacedCount,
        #[Derived] public int $possibleDuplicateCount,
        public ?string $failure,
        public int $madeCount,
        public int $changedCount,
        public int $unchangedCount,
        public int $refusedCount,
        #[Derived] public int $settledCount,
        #[References('integrationKey')] public ?Reference $startedByIntegrationKey,
        public ImportRunType $type,
        public ?\DateTimeInterface $changedSince,
        /** @var array<string, object> */
        #[IncludeDependent(ImportRunInclude::class)] public ?array $included = null,
        /** @var list<ImportRunInclude> */
        #[IncludeDependent(ImportRunInclude::class)] public ?array $includable = null,
        /** @var list<ImportRunInclude> */
        #[IncludeDependent(ImportRunInclude::class)] public ?array $includeWaiting = null,
    ) {}

    /**
     * The run with what its read gives beside it for the includes named.
     *
     * @param  Included  $included  What the reader of includes gave.
     */
    public function withIncluded(Included $included): self
    {
        return clone ($this, [
            'included' => $included->values,
            'includable' => self::recordIncludes($included->includable),
            'includeWaiting' => self::recordIncludes($included->waiting),
        ]);
    }

    /**
     * The includes of a run among some names, in their order.
     *
     * @param  list<RecordIncludeName>  $names  The names.
     * @return list<ImportRunInclude>
     */
    private static function recordIncludes(array $names): array
    {
        return array_values(array_filter($names, static fn (RecordIncludeName $name): bool => $name instanceof ImportRunInclude));
    }

    /**
     * The answer for a run as read.
     *
     * @param  ImportRunView  $view  The run with what it names.
     * @param  \Closure(PublicId): bool  $mentionGiven  Whether the caller is given a mention of a person, which
     *                                                  decides whether each person the run names is named.
     */
    public static function of(ImportRunView $view, \Closure $mentionGiven): self
    {
        $run = $view->run;
        $named = static fn (?PublicId $personId): ?PublicId => $personId !== null && $mentionGiven($personId) ? $personId : null;

        return new self(
            $run->publicId,
            $view->pluginId,
            $run->dryRun,
            $named($view->personId),
            $run->state,
            $named($view->startedByPersonId),
            $run->startedAt,
            $run->finishedAt,
            $run->unplacedCount,
            $run->possibleDuplicateCount,
            $run->failure,
            $run->madeCount,
            $run->changedCount,
            $run->unchangedCount,
            $run->refusedCount,
            $view->settledCount,
            $view->startedByIntegrationKey,
            $run->type,
            $run->changedSince,
        );
    }
}
