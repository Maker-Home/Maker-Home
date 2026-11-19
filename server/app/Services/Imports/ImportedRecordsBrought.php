<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\Imports\ImportRunState;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * When an import source last brought a record here (docs/design.md MIG-29), derived from its runs and
 * never stored, the one answer a person's freshness and a membership's share: the latest end of a
 * finished run, not a dry one, that brought it. A refresh of one of the people the record is about
 * brought it. A run of the whole source brought it unless that run is the newest of its source and
 * lists every one of the record's references as gone or as not placed, so a record the source no longer
 * gives, or could not place, does not read as brought the minute that run ended. A refused record is not
 * told apart: a run's lines do not say which of them are refusals.
 */
final readonly class ImportedRecordsBrought
{
    /**
     * @param  WorkingStore  $store  Reads the runs and their lines.
     * @param  ImportLinkColumns  $columns  Whether a line says it is gone yet, which the migration that lets a link end adds.
     */
    public function __construct(private WorkingStore $store, private ImportLinkColumns $columns) {}

    /**
     * When some sources last brought a record.
     *
     * @param  list<int>  $pluginIds  The sources a live link of the record is from.
     * @param  string  $type  The type the runs' lines name it by: `people` or `memberships`.
     * @param  list<string>  $references  The sources' ids of the records that lead to it.
     * @param  list<int>  $personIds  The people whose refresh brings it, by row key.
     */
    public function at(array $pluginIds, string $type, array $references, array $personIds): ?\DateTimeImmutable
    {
        return $this->atEach([['pluginIds' => $pluginIds, 'type' => $type, 'references' => $references, 'personIds' => $personIds]])[0];
    }

    /**
     * When the sources last brought each of some records, each asked as {@see at()} asks one, read in a
     * fixed number of statements however many records there are.
     *
     * @param  list<array{pluginIds: list<int>, type: string, references: list<string>, personIds: list<int>}>  $asked  Each record: the sources a live link of it is from, the type the runs' lines name it by, the sources' ids of the records that lead to it, and the people whose refresh brings it.
     * @return list<?\DateTimeImmutable> When each was last brought, in the order asked; null for one never brought.
     */
    public function atEach(array $asked): array
    {
        $plugins = array_values(array_unique(array_merge([], ...array_map(static fn (array $one): array => $one['pluginIds'], $asked))));
        if ($plugins === []) {
            return array_map(static fn (array $one): null => null, $asked);
        }
        $people = array_values(array_unique(array_merge([], ...array_map(static fn (array $one): array => $one['personIds'], $asked))));
        $finished = fn (): Builder => $this->store->table(WorkingTable::ImportRuns)->whereIn('plugin_id', $plugins)
            ->where('state', ImportRunState::Finished->value)->where('dry_run', false);
        $refreshed = [];
        if ($people !== []) {
            foreach ($finished()->whereIn('person_id', $people)->groupBy('plugin_id', 'person_id')->selectRaw('plugin_id, person_id, max(finished_at) as finished_at')->get() as $row) {
                $refreshed[(int) $row->plugin_id][(int) $row->person_id] = (string) $row->finished_at;
            }
        }
        $newest = [];
        foreach ($finished()->whereNull('person_id')->groupBy('plugin_id')->selectRaw('plugin_id, max(id) as id')->get() as $row) {
            $newest[(int) $row->plugin_id] = (int) $row->id;
        }
        $ended = $newest === [] ? [] : array_map(strval(...), $finished()->whereIn('id', array_values($newest))->pluck('finished_at', 'id')->all());
        $listed = [];
        $references = array_values(array_unique(array_merge([], ...array_map(static fn (array $one): array => $one['references'], $asked))));
        if ($newest !== [] && $references !== [] && $this->columns->ends()) {
            foreach ($this->store->table(WorkingTable::ImportUnplacedRecords)->whereIn('import_run_id', array_values($newest))->whereIn('source_reference', $references)
                ->where(static fn (Builder $line): Builder => $line->where('not_placed', true)->orWhere('gone', true))
                ->distinct()->get(['import_run_id', 'type', 'source_reference']) as $row) {
                $listed[(int) $row->import_run_id][(string) $row->type][(string) $row->source_reference] = true;
            }
        }
        $answers = [];
        foreach ($asked as $one) {
            $latest = null;
            foreach ($one['pluginIds'] as $pluginId) {
                foreach ($one['personIds'] as $personId) {
                    $latest = self::later($latest, $refreshed[$pluginId][$personId] ?? null);
                }
            }
            $wanted = array_values(array_unique($one['references']));
            foreach (array_values(array_unique($one['pluginIds'])) as $pluginId) {
                $runId = $newest[$pluginId] ?? null;
                if ($runId === null) {
                    continue;
                }
                $gone = count(array_intersect_key($listed[$runId][$one['type']] ?? [], array_flip($wanted)));
                if ($wanted !== [] && $gone >= count($wanted)) {
                    continue;
                }
                $latest = self::later($latest, $ended[$runId] ?? null);
            }
            $answers[] = $latest === null ? null : CarbonImmutable::parse($latest)->utc()->toDateTimeImmutable();
        }

        return $answers;
    }

    /**
     * The later of two moments as the runs' table holds them; null where neither is.
     *
     * @param  ?string  $one  A moment, or null.
     * @param  ?string  $other  Another, or null.
     */
    private static function later(?string $one, ?string $other): ?string
    {
        if ($one === null || $other === null) {
            return $one ?? $other;
        }

        return CarbonImmutable::parse($other) > CarbonImmutable::parse($one) ? $other : $one;
    }
}
