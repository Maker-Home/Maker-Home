<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\People\PersonMerger;
use App\Contracts\PermissionAnswer;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Access\ToolSessionEndReason;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Services\Access\AccessRecords;
use App\Services\Access\ToolSessionActivitySource;
use App\Services\Access\ToolSessionsTable;
use App\Support\Api\Caller;
use App\Support\Api\MergedBound;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Activity\ReadsUnderMirrors;
use Tests\Support\Api\ScriptedReauthentications;

/**
 * A tool session as hardware, a merge and a person's activity see it (docs/design.md ACC-9, HW-7, MEM-14,
 * ADM-2), the clock stopped. The hardware's `session`: the open session its key opened, naming nobody, in
 * its read, in a row of its list and in its key's read of its own state; none for a key with no open
 * session; read at the same cost for a page however many are in session, and not at all where no piece has a working key. A reader
 * revoked or retired ends its open session as stopped, at that moment. A merge moves a person's sessions
 * to the person kept. A person's activity has a line for each session, open or ended, kept to the caller's
 * reach and held back without a recent reauthentication, and the holder's scan off reads among their scans
 * as a session ended, with its tool and how long it ran, and not as refused.
 */
final class ToolSessionHardwareTest extends ToolSessionsTestCase
{
    use ReadsUnderMirrors;

    public function test_the_hardware_answers_its_open_session_in_its_read_its_row_and_its_own_state(): void
    {
        $tool = $this->tool();
        $reader = $this->readerAt($tool);
        $idle = $this->readerAt($tool);
        $id = (string) $this->scan($this->states->inGoodStanding('Sample Member One'), $reader)->json('sessionId');
        $expected = ['id' => $id, 'startedAt' => CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s.u\Z'), 'endsAt' => CarbonImmutable::now()->addSeconds(14400)->utc()->format('Y-m-d\TH:i:s.u\Z')];

        $read = $this->readHardware($reader['id']);
        $this->assertAnswersAsDeclared($read);
        $session = $read->json('session');
        $this->assertIsArray($session);
        $this->assertSame(array_keys($expected), array_keys(ApiTestCase::withoutTags($session)));
        $this->assertSame($id, $session['id']);
        $own = $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $reader['headers'])->assertStatus(200);
        $this->assertSame($id, $own->json('hardware.session.id'), 'A restarted reader learns its session from its own state.');
        $this->assertStringNotContainsString('Sample Member One', (string) $own->getContent());
        $rows = $this->callOperation('GET', '/api/v1/hardware?limit=100', headers: $this->manager['headers'])->assertStatus(200)->json('items');
        $this->assertIsArray($rows);
        $byId = array_column($rows, 'session', 'id');
        $this->assertSame($id, $byId[$reader['id']]['id'] ?? null);
        $this->assertNull($this->readHardware($idle['id'])->json('session'), 'A key with no open session has none.');
        $this->assertNull($this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $idle['headers'])->json('hardware.session'));
    }

    public function test_a_page_of_hardware_reads_its_sessions_at_the_same_cost_however_many_and_none_without_a_working_key(): void
    {
        $tool = $this->tool();
        $readers = [$this->readerAt($tool), $this->readerAt($tool), $this->readerAt($this->tool())];
        $page = fn (): mixed => $this->callOperation('GET', '/api/v1/hardware?limit=100', headers: $this->manager['headers'])->assertStatus(200);
        $this->scan($this->states->inGoodStanding(), $readers[0]);
        $few = $this->sessionStatements($page);
        $this->scan($this->states->inGoodStanding(), $readers[2]);

        $this->assertSame($few, $this->sessionStatements($page), 'Two pieces in session cost what one does.');
        $added = $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader '.$this->ids->next()->value, 'type' => 'reader'], $this->manager['headers'])->assertStatus(201)->json('id');
        $this->assertSame(0, $this->sessionStatements(fn (): mixed => $this->readHardware((string) $added)), 'A piece with no working key asks nothing of sessions.');
    }

    public function test_revoking_or_retiring_a_reader_ends_its_open_session_as_stopped_then(): void
    {
        foreach (['revoking its key' => true, 'retiring it' => false] as $path => $revoking) {
            $tool = $this->tool();
            $reader = $this->readerAt($tool);
            $id = (string) $this->scan($this->states->inGoodStanding(), $reader)->json('sessionId');
            $this->travel(7)->minutes();
            $piece = (new Hardware)->newQuery()->where('public_id', $reader['id'])->sole();
            $keyId = (string) (new IntegrationKey)->newQuery()->where('hardware_id', $piece->id)->whereNull('revoked_at')->value('public_id');

            $this->callOperationFromRead('DELETE', $revoking ? '/api/v1/integrationKeys/'.$keyId : '/api/v1/hardware/'.$reader['id'], headers: $this->manager['headers'])->assertStatus(200);

            $session = $this->storedSession($id);
            $this->assertSame(ToolSessionEndReason::Stopped, $session->end_reason, "Ended by {$path}.");
            $this->assertTrue($session->ended_at?->equalTo(CarbonImmutable::now()));
            $this->assertFalse($this->readTool($tool)->json('inUse'), 'The tool is free at once.');
        }
    }

    public function test_a_merge_moves_a_persons_sessions_to_the_person_kept(): void
    {
        $reader = $this->readerAt($this->tool());
        $merged = $this->states->inGoodStanding();
        $kept = $this->states->inGoodStanding();
        $id = (string) $this->scan($merged, $reader)->json('sessionId');

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame($kept->id, $this->storedSession($id)->person_id);
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'toolSession')->where('record_public_id', $id)->where('action', 'updated')->count());
    }

    public function test_a_persons_activity_has_a_line_for_each_session_kept_to_the_callers_reach_and_its_reauthentication(): void
    {
        $own = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value], $this->manager['headers'])->assertStatus(201)->json('id');
        $tool = $this->tool(['areaId' => $own]);
        $reader = $this->readerAt($tool);
        $person = $this->states->inGoodStanding();
        $ended = (string) $this->scan($person, $reader)->json('sessionId');
        $this->travel(90)->seconds();
        $this->scan($person, $reader);
        $this->travel(1)->minutes();
        $open = (string) $this->scan($person, $reader)->json('sessionId');
        $this->travel(2)->minutes();

        $items = $this->activity($person)->json('items');
        $this->assertIsArray($items);
        $this->assertSame([$open, $ended], array_column($items, 'recordId'));
        $this->assertSame([['toolSession', 'open'], ['toolSession', 'ended']], [[$items[0]['type'], $items[0]['what']], [$items[1]['type'], $items[1]['what']]]);
        $this->assertSame(['toolId' => $tool, 'tool' => $this->toolOf($tool)->name, 'seconds' => '120'], ApiTestCase::withoutTags($items[0]['facts']));
        $this->assertSame(['toolId' => $tool, 'tool' => $this->toolOf($tool)->name, 'seconds' => '90', 'endReason' => 'scannedOff'], ApiTestCase::withoutTags($items[1]['facts']));
        $this->assertNull($items[0]['place']);

        $area = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value], $this->manager['headers'])->assertStatus(201)->json('id');
        foreach ([$own => 2, $area => 0] as $limit => $lines) {
            $steward = $this->callers->caller($this->steward($limit)['person']);
            $source = new ToolSessionActivitySource($this->app->make(AccessRecords::class), $this->app->make(ToolSessionsTable::class), $this->app->make(PermissionAnswer::class), static fn (): Caller => $steward, $this->app->make(ClockInterface::class));
            $this->assertCount($lines, $source->lines($person, MergedBound::newest(), 10), 'Asked for a caller limited to an area, the source gives the sessions at its tools alone.');
        }
        $reauthentications = $this->app->make(ReauthenticationVerifier::class);
        $this->assertInstanceOf(ScriptedReauthentications::class, $reauthentications);
        $reauthentications->given = false;
        $this->activity($person)->assertJsonPath('waitingOnReauthentication', ['toolSession'])->assertJsonPath('items', []);

        $caller = $this->callers->caller($this->manager['person']);
        $this->assertReadsUnderMirrors($this->app->make(ToolSessionActivitySource::class, ['caller' => static fn (): Caller => $caller]), $person);
    }

    public function test_a_scan_off_reads_in_a_persons_activity_as_a_session_ended_and_not_as_refused(): void
    {
        $tool = $this->tool();
        $reader = $this->readerAt($tool);
        $person = $this->states->inGoodStanding();
        $this->scan($person, $reader);
        $this->travel(12)->minutes();
        $this->scan($person, $reader)->assertJsonPath('reason', 'sessionEnded');

        $items = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/activity?types=scan', headers: $this->manager['headers'])->assertStatus(200)->json('items');

        $this->assertIsArray($items);
        $this->assertSame([['scan', 'sessionEnded'], ['scan', 'allowed']], array_map(static fn (array $item): array => [$item['type'], $item['what']], $items));
        $this->assertSame(['credentialType' => 'badge', 'toolId' => $tool, 'tool' => $this->toolOf($tool)->name, 'seconds' => '720'], ApiTestCase::withoutTags($items[0]['facts']), 'The tool and how long it ran, and no reason.');
    }

    /**
     * A person's tool session lines.
     *
     * @param  Person  $person  The person.
     * @param  ?array<string, string>  $as  The caller's headers; the manager's where none are given.
     * @return TestResponse<Response>
     */
    private function activity(Person $person, ?array $as = null): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/activity?types=toolSession', headers: $as ?? $this->manager['headers'])->assertStatus(200);
    }

    /**
     * How many statements some work sends that read the tool sessions.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function sessionStatements(\Closure $work): int
    {
        /** @var \ArrayObject<int, string> $seen */
        $seen = new \ArrayObject;
        DB::listen(static function (QueryExecuted $query) use ($seen): void {
            if (str_contains($query->sql, 'from "tool_sessions"')) {
                $seen->append($query->sql);
            }
        });
        $work();

        return count($seen);
    }
}
