<?php

/*
 * A person has a legal name and a display name (docs/design.md MEM-13, OPS-11). The one name a person had
 * becomes their display name: the column `people.name` is renamed `display_name` in place. A new column,
 * `people.legal_name`, is filled from it for every person, merged ones included, and is then required, so
 * that both names start as the name the person had. No row of the table is added or removed.
 *
 * Names held as values are rewritten: the people's report's order `name` or `-name`, where a saved view, a
 * schedule or a run keeps it, becomes `displayName` or `-displayName`, as does its column `name` where one
 * of them groups by it. The rows a run of the report kept, for its period and the period before, hold a
 * cell `name`: it becomes `displayName`, and `legalName` is added with the same value, since both names
 * were that name. A hook about a person not yet
 * fanned out that lists `name` among its changed fields lists `displayName` and `legalName` in its place.
 * The kept answers of the keyed operations that answer a person are removed, since a person's answer no
 * longer holds `name`, and Laravel's cache is emptied.
 *
 * It refuses while the job queue holds any job, since a waiting job carries the old name, which no code
 * after this migration reads: the workers empty the queue on the code before it, and a fresh install has
 * none. Audit entries keep the names they were written with, and the rename writes one entry of its own,
 * as the system's doing, naming the column, the field, the operation and the two orders, each with its new
 * name, and the report's column. Run again, it finds nothing left to rename and writes no second entry.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Audit\AuditPath;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:splitAPersonsName';

    /** The migration's name, which its entry is filed under. */
    private const string NAME = '2026_11_18_482101_split_a_persons_name';

    /** The people's report, whose orders are rewritten. */
    private const string REPORT = 'peopleList';

    /** The orders of the people's report, old to new. */
    private const array SORTS = ['name' => 'displayName', '-name' => '-displayName'];

    /** The tables that keep a report's order. */
    private const array SORT_TABLES = ['saved_views', 'report_schedules', 'report_runs'];

    /** The parts of a run's kept result that hold rows. */
    private const array RESULT_ROWS = ['rows', 'previous'];

    /** The hooks about a person that list the fields that changed. */
    private const array HOOKS = ['person.created', 'person.updated', 'person.merged'];

    /** The keyed operations whose answers were kept for a repeat and that answer a person. */
    private const array KEPT_ANSWERS = ['createPerson', 'recordIdentityCheck'];

    /**
     * Refuse while a job waits, rename the column and add the legal name, rewrite the names held in rows,
     * and write the rename's entry.
     *
     * @throws RuntimeException While the job queue holds a job.
     */
    public function up(): void
    {
        $waiting = (int) DB::scalar('SELECT count(*) FROM jobs');
        if ($waiting > 0) {
            throw new RuntimeException("The job queue holds {$waiting} job(s) under the old names, which no code after this migration can work. Let the workers empty the queue on the code before it, then upgrade again.");
        }
        if (Schema::hasColumn('people', 'name')) {
            Schema::table('people', function (Blueprint $table): void {
                $table->renameColumn('name', 'display_name');
            });
        }
        if (! Schema::hasColumn('people', 'legal_name')) {
            Schema::table('people', function (Blueprint $table): void {
                $table->text('legal_name')->nullable();
            });
            DB::update('UPDATE people SET legal_name = display_name WHERE legal_name IS NULL');
            DB::statement('ALTER TABLE people ALTER COLUMN legal_name SET NOT NULL');
        }

        foreach (self::SORTS as $old => $new) {
            foreach (self::SORT_TABLES as $table) {
                DB::update("UPDATE {$table} SET sort = ? WHERE sort = ? AND report_key = ?", [$new, $old, self::REPORT]);
            }
        }
        // The report's column `name` is now `displayName`, where a view, a schedule or a run groups by it.
        foreach (self::SORT_TABLES as $table) {
            DB::update("UPDATE {$table} SET group_by = 'displayName' WHERE group_by = 'name' AND report_key = ?", [self::REPORT]);
        }
        // A kept row's cell `name` is both names now.
        foreach (self::RESULT_ROWS as $part) {
            DB::update(<<<SQL
                UPDATE report_runs SET result = jsonb_set(result, '{{$part}}', (
                    SELECT coalesce(jsonb_agg(CASE WHEN (kept.value->'c'->'name') IS NOT NULL
                        THEN jsonb_set(kept.value, '{c}', ((kept.value->'c') - 'name') || jsonb_build_object('displayName', kept.value->'c'->'name', 'legalName', kept.value->'c'->'name'))
                        ELSE kept.value END ORDER BY kept.position), '[]'::jsonb)
                    FROM jsonb_array_elements(result->'{$part}') WITH ORDINALITY AS kept(value, position)))
                WHERE report_key = ? AND jsonb_typeof(result->'{$part}') = 'array' AND jsonb_path_exists(result->'{$part}', '$[*].c.name')
                SQL, [self::REPORT]);
        }
        $hooks = implode(', ', array_map(static fn (string $hook): string => "'{$hook}'", self::HOOKS));
        DB::statement(<<<SQL
            UPDATE hook_outbox SET changed_fields = (
                SELECT coalesce(jsonb_agg(field ORDER BY position, part), '[]'::jsonb)
                FROM jsonb_array_elements(changed_fields) WITH ORDINALITY AS listed(value, position)
                CROSS JOIN LATERAL (
                    SELECT to_jsonb(name) AS field, part FROM unnest(CASE WHEN listed.value = '"name"'::jsonb THEN ARRAY['displayName', 'legalName'] ELSE ARRAY[listed.value #>> '{}'] END) WITH ORDINALITY AS named(name, part)
                ) AS fields)
            WHERE name IN ({$hooks}) AND fanned_out_at IS NULL AND jsonb_typeof(changed_fields) = 'array' AND changed_fields @> '["name"]'::jsonb
            SQL);
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
        DB::statement('DELETE FROM cache');

        $renamed = [
            'column.people.name' => ['people.name', 'people.display_name'],
            'field.person.name' => ['name', 'displayName'],
            'operation.changePersonName' => ['changePersonName', 'setPersonLegalName'],
        ];
        foreach (self::SORTS as $old => $new) {
            $renamed["sort.peopleList.{$old}"] = [$old, $new];
        }
        $renamed['reportColumn.peopleList.name'] = ['name', 'displayName'];
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static fn (): bool => app(AuditPath::class)->recordRename(self::NAME, $renamed));
    }
};
