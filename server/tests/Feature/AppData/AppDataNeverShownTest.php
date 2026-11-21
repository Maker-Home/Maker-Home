<?php

declare(strict_types=1);

namespace Tests\Feature\AppData;

use App\Contracts\Includes\RecordInclude;
use App\Models\AppData\AppData;
use App\Services\Includes\RecordIncludes;
use App\Services\Memberships\MembershipDays;
use App\Services\People\PeopleSearchSource;
use App\Services\Reports\ReportDefinitions;
use App\Support\Reports\ReportQuery;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;

/**
 * What an app keeps is shown nowhere else (docs/design.md API-27, SEC-3, AUD-9, LOG-3): it registers with
 * nothing that gathers what is known of a person, so a marker an app keeps is in none of the person's read
 * with every include, the list of people as its export runs it, the person's search document, the audit
 * entries of the write, and the log lines of the calls that wrote and read it.
 */
final class AppDataNeverShownTest extends AppDataTestCase
{
    public function test_a_marker_an_app_keeps_is_in_no_read_export_search_document_audit_entry_or_log_line(): void
    {
        [$person, $as, $client] = $this->throughApp();
        $marker = 'marker'.bin2hex(random_bytes(8));
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);

        $this->change($person, $client, ['note' => $marker, 'inside' => [$marker => $marker]], $as)->assertStatus(200);
        $this->assertStringContainsString($marker, (string) $this->read($person, $client, $as)->assertStatus(200)->getContent(), 'The marker is kept, so its absence elsewhere means something.');

        $includes = implode(',', array_map(static fn (RecordInclude $include): string => (string) $include->name()->value, $this->app->make(RecordIncludes::class)->of('readPerson')));
        $this->assertNotSame('', $includes);
        $read = (string) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'?include='.$includes, headers: $as)->assertStatus(200)->getContent();
        $this->assertStringNotContainsString($marker, $read, 'The person\'s read with every include.');

        $days = $this->app->make(MembershipDays::class);
        $people = $this->app->make(ReportDefinitions::class)->find('peopleList');
        $this->assertNotNull($people);
        $rows = json_encode($people->rows(new ReportQuery($days->today(), $days->today(), $days->now()), 100_000), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString($person->public_id, $rows, 'The person is in the export.');
        $this->assertStringNotContainsString($marker, $rows, 'The export of the list of people.');

        $documents = json_encode($this->app->make(PeopleSearchSource::class)->documents([$person->public_id]), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString($person->public_id, $documents);
        $this->assertStringNotContainsString($marker, $documents, 'The person\'s search document.');

        $row = $this->stored(AppData::class)->where('person_id', $person->id)->sole();
        $entries = json_encode(DB::table('audit_entries')->where('record_public_id', $row->public_id)->get()->all(), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString($row->public_id, $entries, 'The write is in the trail.');
        $this->assertStringNotContainsString($marker, $entries, 'The audit entry.');

        $lines = json_encode($log->entries(), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('Request answered', $lines, 'The calls were logged.');
        $this->assertStringNotContainsString($marker, $lines, 'The calls\' log lines.');
    }
}
