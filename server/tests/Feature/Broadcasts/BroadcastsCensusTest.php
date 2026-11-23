<?php

declare(strict_types=1);

namespace Tests\Feature\Broadcasts;

use App\Contracts\People\PersonMerger;
use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\WorkingTable;
use App\Models\Broadcasts\Broadcast;
use App\Models\Broadcasts\BroadcastList;
use App\Models\Broadcasts\BroadcastSharedPlace;
use App\Models\People\Person;
use App\Services\Broadcasts\BroadcastBook;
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
 * The broadcasts part's records pass the audit census (docs/design.md AUD-9, R51), its recipients are a working
 * table, a merge moves who ordered a broadcast's send and who a send goes to, and the secret of the link an
 * email carries is in that email alone (R42, LOG-3).
 */
final class BroadcastsCensusTest extends BroadcastsTestCase
{
    /** The part's records. */
    private const array MODELS = [Broadcast::class, BroadcastList::class, BroadcastSharedPlace::class];

    /** The part's record tables. */
    private const array TABLES = ['broadcasts', 'broadcast_lists', 'broadcast_shared_places'];

    public function test_every_broadcasts_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_broadcasts_table_has_a_default_or_a_foreign_key_that_acts_and_the_recipients_are_working_state(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
        $this->assertNotContains('broadcast_recipients', AuditedModelCensus::recordTables());
        $this->assertSame('broadcast_recipients', WorkingTable::BroadcastRecipients->value);
    }

    public function test_a_merge_moves_the_orderer_of_a_broadcast_and_its_recipients_to_the_person_kept(): void
    {
        [$merged, $address] = $this->knownMember();
        $kept = $this->people->person();
        $number = $this->textable($merged);
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list, $this->app->make(ListSubscriptions::class)->address($address));
        $broadcast = $this->broadcasts->draft([$list], [BroadcastChannel::Text]);
        $this->app->make(BroadcastBook::class)->orderSend($broadcast, now()->addMinute()->toImmutable(), ActedBy::person($merged), static fn (Broadcast $locked): ?Refusal => null);
        $this->travel(2)->minutes();
        // The run's tests share one database, and another may have left a broadcast due: the tick starts this one among them.
        $this->assertGreaterThanOrEqual(1, $this->tick()->started);
        $this->assertSame(1, DB::table('broadcast_recipients')->where('broadcast_id', $broadcast->id)->where('person_id', $merged->id)->count());

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame($kept->id, (int) DB::table('broadcasts')->where('id', $broadcast->id)->value('ordered_by_person_id'));
        $this->assertSame(1, DB::table('broadcast_recipients')->where('broadcast_id', $broadcast->id)->where('destination', $number)->where('person_id', $kept->id)->count());
    }

    public function test_the_secret_of_the_link_an_email_carries_is_in_no_log_no_job_and_no_record(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(SinglePurposeLinkService::class);
        $list = $this->lists->subscribed();
        $address = $this->lists->subscribedTo($list);
        $broadcast = $this->broadcasts->ordered($this->broadcasts->draft([$list]), now()->toImmutable());

        $this->tick();
        $this->work($broadcast);

        $oneClick = (string) $this->outbox->to($address->address)[0]->unsubscribeAddress;
        $this->assertSame(1, preg_match('#\?secret=([A-Za-z0-9_-]{20,})$#', $oneClick, $found), 'The email carries a secret.');
        $secret = $found[1] ?? '';
        $this->assertStringNotContainsString($secret, json_encode($log->entries(), JSON_THROW_ON_ERROR));
        foreach (['audit_entries', 'jobs', 'failed_jobs', 'messages', 'broadcast_recipients', 'single_purpose_links', 'log_entries'] as $table) {
            $this->assertFalse(TableText::anyHolds([$table], $secret), "Nothing in {$table} holds it.");
        }
        $this->assertNotNull(DB::table('broadcast_recipients')->where('broadcast_id', $broadcast->id)->value('link_id'), 'The row names the link by its id alone.');
    }
}
