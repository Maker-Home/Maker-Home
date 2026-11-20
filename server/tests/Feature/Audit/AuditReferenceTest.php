<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Services\Audit\AuditFingerprinter;
use App\Support\Audit\AuditPathViolation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;
use Tests\Support\Audit\AuditedLink;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\Things;
use Tests\Support\Database\DatabaseOfItsOwn;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/**
 * A column that refers to another row enters the trail as the referred record's public id, under its
 * API-side name, and never as a row key (docs/design.md SEC-10, AUD-9).
 *
 * Its test that takes seconds is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class AuditReferenceTest extends TestCase
{
    use DatabaseOfItsOwn;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuditTestTables::ensure();
        $this->app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
    }

    public function test_a_changed_reference_shows_two_public_ids_and_no_row_key(): void
    {
        [$first, $second] = DB::transaction(fn (): array => [Things::create(['name' => 'first']), Things::create(['name' => 'second'])]);
        $link = DB::transaction(fn (): AuditedLink => Things::link(['label' => 'pointing', 'audited_thing_id' => $first->id]));

        DB::transaction(function () use ($link, $second): void {
            $link->audited_thing_id = $second->id;
            $link->save();
        });

        $entries = DB::table('audit_entries')->where('record_public_id', $link->public_id)->orderBy('sequence')->get()->all();
        $this->assertCount(2, $entries);
        /** @var object{changes: string} $updated */
        $updated = $entries[1];
        /** @var list<array<string, mixed>> $changes */
        $changes = json_decode($updated->changes, true, 8, JSON_THROW_ON_ERROR);
        $this->assertEquals([['field' => 'auditedThingId', 'auditClass' => 'ordinary', 'before' => $first->public_id, 'after' => $second->public_id]],
            ApiTestCase::withoutTags(array_values(array_filter($changes, static fn (array $change): bool => $change['field'] !== 'updatedAt'))));

        $keys = [(string) $first->id, (string) $second->id, (string) $link->id];
        foreach ($entries as $entry) {
            $chained = array_intersect_key((array) $entry, array_flip(AuditFingerprinter::CHAINED));
            $this->assertSame(AuditFingerprinter::CHAINED, array_keys(array_intersect_key(array_flip(AuditFingerprinter::CHAINED), $chained)), 'The fingerprint reads every chained column.');
            /** @var list<array<string, mixed>> $entryChanges */
            $entryChanges = json_decode((string) $chained['changes'], true, 8, JSON_THROW_ON_ERROR);
            foreach ($entryChanges as $change) {
                $this->assertNotContains($change['field'], ['audited_thing_id', 'id']);
                foreach (['before', 'after'] as $side) {
                    if (in_array($change['field'], ['auditedThingId', 'jobId'], true) && array_key_exists($side, $change)) {
                        $this->assertNotContains((string) $change[$side], $keys);
                    }
                }
            }
            $this->assertSame(['id', ...AuditFingerprinter::CHAINED, 'fingerprint', ...AuditFingerprinter::CHAINED_WHEN_SET], array_keys((array) $entry), 'An entry holds no column but its own key, the chained facts and its fingerprint.');
        }
    }

    #[Group('slow')]
    public function test_a_reference_to_a_working_tables_row_is_recorded_as_changed_with_no_value(): void
    {
        // The link holds the job it names from being deleted, so both are made in a database of the test's
        // own: the run's job queue keeps no job of this test's and no row that holds one there.
        $this->inDatabaseOfItsOwn('r', true, function (): void {
            AuditTestTables::ensure();
            $jobId = DB::table('jobs')->insertGetId(['queue' => 'auditTest', 'payload' => '{}', 'attempts' => 0, 'available_at' => 0, 'created_at' => 0]);

            $link = DB::transaction(fn (): AuditedLink => Things::link(['label' => 'queued', 'job_id' => $jobId]));

            /** @var object{changes: string} $entry */
            $entry = DB::table('audit_entries')->where('record_public_id', $link->public_id)->first();
            /** @var list<array<string, mixed>> $changes */
            $changes = json_decode($entry->changes, true, 8, JSON_THROW_ON_ERROR);
            $this->assertContains(['field' => 'jobId', 'auditClass' => 'ordinary'], ApiTestCase::withoutTags($changes));
        });
    }

    public function test_an_undeclared_reference_is_refused_at_the_save(): void
    {
        $this->expectException(AuditPathViolation::class);
        $this->expectExceptionMessage('audited_thing_id');
        DB::transaction(fn (): mixed => Things::unreferencedLink(['label' => 'loose', 'audited_thing_id' => null]));
    }
}
