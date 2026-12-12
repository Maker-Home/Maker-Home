<?php

declare(strict_types=1);

namespace App\Services\Tasks;

use App\Enums\Catalogue\TaskListKey;
use App\Enums\Tasks\TaskRecordType;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Tasks\TaskResolution;
use App\Support\PublicId;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use App\Support\Tasks\FaultGroup;
use App\Support\Tasks\FaultOccurrence;
use App\Support\Tasks\FoldedFault;
use App\Support\Tasks\TaskResolutionDetails;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The one decider of how the occurrences of the two task lists that count repeats make their tasks
 * (docs/design.md QUE-2, LOG-5, SEC-28, P6): the occurrences of one fingerprint are one task, which counts
 * those after the last resolution of that fingerprint and within the age.
 *
 * The occurrences of a fingerprint after its last resolution are taken in order. A gap between one and the
 * next longer than the age breaks them into spells, since the task left by age at that gap and its older
 * occurrences left with it; the task is the last spell. It is in its task list while its newest occurrence is
 * within the age: so a fault that keeps happening stays, its count rising, until a person resolves it. A
 * task list whose occurrences leave by a fact of their own (a failed job, until it is tried again) gives no age,
 * and then every occurrence after the resolution counts. Nothing of a task is stored: the fold is worked
 * out by the database at each read, from the occurrences a reader names, a query of its own table or a
 * list it read, and the resolutions.
 *
 * A task's id is made from the task list, the type of record and the fingerprint, under a key derived from the
 * master key for this purpose alone, so it is the same at every read and across repeats, as long and as hard
 * to guess as a random one, and says nothing of the fault (SEC-10). Its assignment, notes and resolutions are
 * kept by the fingerprint, so a change of the master key, which changes every task's id, loses none of them.
 */
final readonly class FaultGroups
{
    /** The purpose of the key the tasks' ids are made under. */
    public const string PURPOSE_NAME = 'taskGroupIds';

    /**
     * @param  ConnectionResolverInterface  $connections  The database the fold is worked out in. Its default connection is asked at each call.
     * @param  Keyring  $keyring  Gives the key the ids are made under.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Keyring $keyring,
    ) {}

    /**
     * The id of the task of a fingerprint.
     *
     * @param  TaskListKey  $taskList  Its task list.
     * @param  TaskRecordType  $type  The type of record its occurrences are.
     * @param  string  $fingerprint  What they share.
     */
    public function id(TaskListKey $taskList, TaskRecordType $type, string $fingerprint): PublicId
    {
        $key = $this->keyring->derivedKey(new KeyPurpose(self::PURPOSE_NAME, 1));

        return PublicId::fromBits(substr(hash_hmac('sha256', $taskList->value."\x1F".$type->value."\x1F".$fingerprint, $key, true), 0, 16));
    }

    /**
     * The tasks some occurrences a reader read make.
     *
     * @param  TaskListKey  $taskList  The task list.
     * @param  TaskRecordType  $type  The type of record the occurrences are.
     * @param  list<FaultOccurrence>  $occurrences  The occurrences, in any order.
     * @param  ?CarbonImmutable  $kept  The earliest a task's newest occurrence may be for it to be in the task list; null where its occurrences leave by a fact of their own, or for a task read whether or not it is in the task list.
     * @param  ?int  $ageSeconds  The age: a gap longer than it between two occurrences breaks them into spells; null where its occurrences leave by a fact of their own.
     * @return list<FoldedFault> In the order of their first occurrence counted.
     */
    public function foldListed(TaskListKey $taskList, TaskRecordType $type, array $occurrences, ?CarbonImmutable $kept, ?int $ageSeconds): array
    {
        if ($occurrences === []) {
            return [];
        }
        $rows = [];
        $bindings = [];
        foreach ($occurrences as $occurrence) {
            $rows[] = '(?::text, ?::bigint, ?::text, ?::timestamptz, ?::timestamptz, ?::bigint)';
            array_push($bindings, $occurrence->fingerprint, $occurrence->order, $occurrence->id, self::stamp($occurrence->firstAt), self::stamp($occurrence->lastAt), $occurrence->weight);
        }
        $source = 'SELECT * FROM (VALUES '.implode(', ', $rows).') AS listed (fp, ord, public_id, first_at, last_at, weight)';

        return $this->fold($taskList, $type, $source, $bindings, array_values(array_unique(array_map(static fn (FaultOccurrence $occurrence): string => $occurrence->fingerprint, $occurrences))), $kept, $ageSeconds);
    }

    /**
     * The tasks the occurrences of a query make.
     *
     * @param  TaskListKey  $taskList  The task list.
     * @param  TaskRecordType  $type  The type of record the occurrences are.
     * @param  string  $source  A query that gives each occurrence as `fp`, `ord`, `public_id`, `first_at`, `last_at` and `weight`.
     * @param  list<mixed>  $bindings  Its values.
     * @param  list<string>  $fingerprints  The fingerprints it can give, whose resolutions are read.
     * @param  ?CarbonImmutable  $kept  As for {@see foldListed()}.
     * @param  ?int  $ageSeconds  As for {@see foldListed()}.
     * @return list<FoldedFault> In the order of their first occurrence counted.
     */
    public function fold(TaskListKey $taskList, TaskRecordType $type, string $source, array $bindings, array $fingerprints, ?CarbonImmutable $kept, ?int $ageSeconds): array
    {
        if ($fingerprints === []) {
            return [];
        }
        $resolutions = $this->lastResolutions($taskList, $type, $fingerprints);
        $resolved = ['SELECT NULL::text AS fp, NULL::timestamptz AS resolved_at WHERE false'];
        $resolvedBindings = [];
        foreach ($resolutions as $fingerprint => $resolution) {
            $resolved[] = 'SELECT ?::text, ?::timestamptz';
            array_push($resolvedBindings, $fingerprint, self::stamp($resolution->resolved_at));
        }
        $gap = $ageSeconds === null ? null : max(1, $ageSeconds);
        $sql = 'WITH occurrences AS ('.$source.'), '
            .'resolved AS ('.implode(' UNION ALL ', $resolved).'), '
            .'counted AS (SELECT occurrences.* FROM occurrences LEFT JOIN resolved USING (fp) WHERE resolved.resolved_at IS NULL OR occurrences.last_at > resolved.resolved_at), '
            .'marked AS (SELECT *, MAX(last_at) OVER (PARTITION BY fp ORDER BY ord ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING) AS before_last FROM counted), '
            .'spells AS (SELECT *, SUM(CASE WHEN before_last IS NULL OR (?::bigint IS NOT NULL AND extract(epoch FROM first_at - before_last) > ?::bigint) THEN 1 ELSE 0 END) '
            .'OVER (PARTITION BY fp ORDER BY ord) AS spell FROM marked), '
            .'latest AS (SELECT *, MAX(spell) OVER (PARTITION BY fp) AS last_spell FROM spells) '
            .'SELECT fp, SUM(weight) AS total, MIN(first_at) AS since, MAX(last_at) AS last_at, '
            .'(array_agg(public_id ORDER BY last_at DESC, ord DESC))[1] AS newest_id FROM latest WHERE spell = last_spell '
            .'GROUP BY fp HAVING ?::timestamptz IS NULL OR MAX(last_at) > ?::timestamptz ORDER BY MIN(first_at), fp';
        $keptAt = $kept === null ? null : self::stamp($kept);
        /** @var list<\stdClass> $rows */
        $rows = $this->connections->connection()->select($sql, [...$bindings, ...$resolvedBindings, $gap, $gap, $keptAt, $keptAt]);
        $people = Person::query()->whereKey(array_values(array_filter(array_map(static fn (TaskResolution $resolution): ?int => $resolution->resolved_by_person_id, $resolutions))))->get()->keyBy('id');
        $keys = IntegrationKey::query()->whereKey(array_values(array_filter(array_map(static fn (TaskResolution $resolution): ?int => $resolution->resolved_by_integration_key_id, $resolutions))))->get()->keyBy('id');
        $folded = [];
        foreach ($rows as $row) {
            $fingerprint = (string) $row->fp;
            $resolution = $resolutions[$fingerprint] ?? null;
            $last = null;
            if ($resolution !== null) {
                $person = $resolution->resolved_by_person_id === null ? null : $people->get($resolution->resolved_by_person_id);
                $key = $resolution->resolved_by_integration_key_id === null ? null : $keys->get($resolution->resolved_by_integration_key_id);
                $last = new TaskResolutionDetails($person instanceof Person ? $person : null, $key instanceof IntegrationKey ? $key : null, $resolution->resolved_at->toDateTimeImmutable());
            }
            $lastSeen = CarbonImmutable::parse((string) $row->last_at)->utc()->toDateTimeImmutable();
            $folded[] = new FoldedFault(
                (string) $row->newest_id,
                CarbonImmutable::parse((string) $row->since)->utc()->toDateTimeImmutable(),
                new FaultGroup($this->id($taskList, $type, $fingerprint), $fingerprint, (int) $row->total, $lastSeen, $last),
            );
        }

        return $folded;
    }

    /**
     * The newest resolution of each of some fingerprints of a task list, by fingerprint.
     *
     * @param  TaskListKey  $taskList  The task list.
     * @param  TaskRecordType  $type  The type of record.
     * @param  list<string>  $fingerprints  The fingerprints.
     * @return array<string, TaskResolution>
     */
    private function lastResolutions(TaskListKey $taskList, TaskRecordType $type, array $fingerprints): array
    {
        $last = [];
        foreach (array_chunk($fingerprints, 1000) as $chunk) {
            $rows = TaskResolution::query()->where('task_list_key', $taskList->value)->where('record_type', $type->value)
                ->whereIn('record_reference', $chunk)->orderBy('resolved_at')->orderBy('id')->get();
            foreach ($rows as $row) {
                $last[$row->record_reference] = $row;
            }
        }

        return $last;
    }

    /**
     * A moment as the database is given it.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    private static function stamp(\DateTimeInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->utc()->format('Y-m-d H:i:s.uP');
    }
}
