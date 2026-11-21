<?php

declare(strict_types=1);

namespace Tests\Feature\Blasts;

use App\Contracts\People\PersonMerger;
use App\Enums\Blasts\BlastChannel;
use App\Enums\WorkingTable;
use App\Models\Blasts\Blast;
use App\Models\Blasts\BlastList;
use App\Models\Blasts\BlastSharedPlace;
use App\Models\People\Person;
use App\Services\Blasts\BlastBook;
use App\Services\MailingLists\ListSubscriptions;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\ActedBy;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\Support\MemoryLogger;
use Tests\Support\TableText;

/**
 * The blasts part's records pass the audit census (docs/design.md AUD-9, R51), its recipients are a working
 * table, a merge moves who ordered a blast's send and who a send goes to, and the secret of the link an
 * email carries is in that email alone (R42, LOG-3).
 */
final class BlastsCensusTest extends BlastsTestCase
{
    /** The part's records. */
    private const array MODELS = [Blast::class, BlastList::class, BlastSharedPlace::class];

    /** The part's record tables. */
    private const array TABLES = ['blasts', 'blast_lists', 'blast_shared_places'];

    public function test_every_blasts_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_blasts_table_has_a_default_or_a_foreign_key_that_acts_and_the_recipients_are_working_state(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
        $this->assertNotContains('blast_recipients', AuditedModelCensus::recordTables());
        $this->assertSame('blast_recipients', WorkingTable::BlastRecipients->value);
    }

    public function test_a_merge_moves_the_orderer_of_a_blast_and_its_recipients_to_the_person_kept(): void
    {
        [$merged, $address] = $this->knownMember();
        $kept = $this->people->person();
        $number = $this->textable($merged);
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list, $this->app->make(ListSubscriptions::class)->address($address));
        $blast = $this->blasts->draft([$list], [BlastChannel::Text]);
        $this->app->make(BlastBook::class)->orderSend($blast, now()->addMinute()->toImmutable(), ActedBy::person($merged), static fn (Blast $locked): ?Refusal => null);
        $this->travel(2)->minutes();
        // The run's tests share one database, and another may have left a blast due: the tick starts this one among them.
        $this->assertGreaterThanOrEqual(1, $this->tick()->started);
        $this->assertSame(1, DB::table('blast_recipients')->where('blast_id', $blast->id)->where('person_id', $merged->id)->count());

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame($kept->id, (int) DB::table('blasts')->where('id', $blast->id)->value('ordered_by_person_id'));
        $this->assertSame(1, DB::table('blast_recipients')->where('blast_id', $blast->id)->where('destination', $number)->where('person_id', $kept->id)->count());
    }

    public function test_the_secret_of_the_link_an_email_carries_is_in_no_log_no_job_and_no_record(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(SinglePurposeLinkService::class);
        $list = $this->lists->subscribed();
        $address = $this->lists->subscribedTo($list);
        $blast = $this->blasts->ordered($this->blasts->draft([$list]), now()->toImmutable());

        $this->tick();
        $this->work($blast);

        $oneClick = (string) $this->outbox->to($address->address)[0]->unsubscribeAddress;
        $this->assertSame(1, preg_match('#\?secret=([A-Za-z0-9_-]{20,})$#', $oneClick, $found), 'The email carries a secret.');
        $secret = $found[1] ?? '';
        $this->assertStringNotContainsString($secret, json_encode($log->entries(), JSON_THROW_ON_ERROR));
        foreach (['audit_entries', 'jobs', 'failed_jobs', 'messages', 'blast_recipients', 'single_purpose_links', 'log_entries'] as $table) {
            $this->assertFalse(TableText::anyHolds([$table], $secret), "Nothing in {$table} holds it.");
        }
        $this->assertNotNull(DB::table('blast_recipients')->where('blast_id', $blast->id)->value('link_id'), 'The row names the link by its id alone.');
    }
}
