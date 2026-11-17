<?php

declare(strict_types=1);

namespace Tests\Feature\CalendarFeeds;

use App\Models\CalendarFeeds\CalendarFeed;
use App\Services\CalendarFeeds\CalendarFeeds;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\Support\MemoryLogger;
use Tests\Support\TableText;

/**
 * A private feed's secret is a secret (docs/design.md API-23, LOG-1, LOG-3, AUD-1, AUD-9, R51): once its
 * address is made and read, and a wrong one tried, the secret is in no column of any table, no audit entry,
 * no log line and no job; the record keeps its fingerprint, which the audit trail holds as set and never by
 * its value, and the trail says who made the address and who replaced it. The feeds' table obeys the audit
 * path: every column declares its class, it has no default, and its reference acts on nothing.
 */
final class CalendarFeedSecretsTest extends CalendarFeedsTestCase
{
    public function test_the_secret_is_in_no_table_no_audit_entry_no_log_line_and_no_job_once_made_and_read(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(CalendarFeeds::class);
        $member = $this->member();
        $replaced = $this->addressOf($member);
        $made = $this->addressOf($member);
        $secret = substr($made['path'], (int) strpos($made['path'], 'secret=') + 7);

        $this->callOperation('GET', $made['path'])->assertStatus(200);
        $this->callOperation('GET', $replaced['path'])->assertStatus(404);

        $this->assertTrue($log->has('info', 'Calendar feed address made'));
        $logged = json_encode($log->entries(), JSON_THROW_ON_ERROR);
        foreach ([$replaced['path'], $made['path']] as $path) {
            $this->assertStringNotContainsString(substr($path, (int) strpos($path, 'secret=') + 11), $logged, 'No log line holds a secret, even past its prefix.');
        }
        $tables = array_values(DB::table('information_schema.tables')->whereRaw('table_schema = current_schema()')->where('table_type', 'BASE TABLE')->orderBy('table_name')
            ->pluck('table_name')->map(static fn (mixed $name): string => (string) $name)->all());
        $this->assertContains('calendar_feeds', $tables);
        $this->assertFalse(TableText::anyHolds($tables, substr($secret, 4)), 'No column of any table holds the secret.');
        $feed = $this->stored(CalendarFeed::class)->where('person_id', $member->id)->sole();
        $this->assertSame(hash('sha256', $secret), $feed->fingerprint, 'The record keeps the fingerprint alone.');
        $this->assertFalse(TableText::anyHolds(['audit_entries', 'audit_sensitive_values', 'jobs'], $feed->fingerprint), 'The trail and the jobs do not hold even the fingerprint.');
        $entries = DB::table('audit_entries')->where('record_type', 'calendarFeed')->whereIn('operation_id', ['makeCalendarFeedAddress'])->where('actor_person_id', $member->public_id)->orderBy('id')->pluck('action')->all();
        $this->assertSame(['created', 'deleted', 'created'], $entries, 'Made, replaced, made again, each by the person.');
    }

    public function test_the_feeds_table_obeys_the_audit_path(): void
    {
        $this->assertContains(CalendarFeed::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([CalendarFeed::class]));
        $this->assertContains('calendar_feeds', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['calendar_feeds']));
    }
}
