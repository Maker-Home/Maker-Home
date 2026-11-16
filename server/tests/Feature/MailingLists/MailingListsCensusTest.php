<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

use App\Enums\MailingLists\ListUnsubscribeWay;
use App\Models\MailingLists\ListSubscription;
use App\Models\MailingLists\ListSubscriptionRequest;
use App\Models\MailingLists\ListUnsubscribe;
use App\Models\MailingLists\MailingList;
use App\Models\MailingLists\MessageAddress;
use App\Services\MailingLists\ListSubscriptions;
use App\Support\Audit\AuditPathViolation;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The mailing lists part's records pass the audit census (docs/design.md AUD-9, R51); an address, a
 * subscription and an unsubscribe are kept as written, never changed and never removed, so an unsubscribe
 * stays with its address for ever (MSG-11; decision 47 of the plan).
 */
final class MailingListsCensusTest extends MailingListsTestCase
{
    /** The part's records. */
    private const array MODELS = [MailingList::class, MessageAddress::class, ListSubscriptionRequest::class, ListSubscription::class, ListUnsubscribe::class];

    /** The part's record tables. */
    private const array TABLES = ['mailing_lists', 'message_addresses', 'list_subscription_requests', 'list_subscriptions', 'list_unsubscribes'];

    public function test_every_mailing_lists_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_mailing_lists_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_an_unsubscribe_its_address_and_a_subscription_are_never_changed_or_removed(): void
    {
        $list = $this->lists->subscribed();
        $address = $this->lists->subscribedTo($list);
        $this->app->make(ListSubscriptions::class)->unsubscribe($address, null, ListUnsubscribeWay::OneClick);
        $kept = [
            $this->stored(ListUnsubscribe::class)->where('message_address_id', $address->id)->firstOrFail(),
            $this->stored(ListSubscription::class)->where('message_address_id', $address->id)->firstOrFail(),
            $this->stored(MessageAddress::class)->whereKey($address->id)->firstOrFail(),
        ];

        foreach ($kept as $record) {
            $record->setAttribute('updated_at', now()->addDay());
            $record->setAttribute('mailing_list_id', null);
            $this->assertThrows(static fn (): bool => DB::transaction(static fn (): bool => $record->save()), AuditPathViolation::class);
            $this->assertThrows(static fn (): ?bool => DB::transaction(static fn (): ?bool => $record->delete()), AuditPathViolation::class);
        }
        $this->assertSame(1, DB::table('list_unsubscribes')->where('message_address_id', $address->id)->count());
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'listUnsubscribe')->where('action', 'created')->where('record_public_id', $kept[0]->public_id)->count());
    }
}
