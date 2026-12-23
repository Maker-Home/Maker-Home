<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

use App\Enums\MailingLists\ListUnsubscribeWay;
use App\Models\MailingLists\ListSubscription;
use App\Models\MailingLists\ListUnsubscribe;
use App\Models\MailingLists\MessageAddress;
use App\Services\MailingLists\ListSubscriptions;
use App\Support\Audit\AuditPathViolation;
use Illuminate\Support\Facades\DB;

/**
 * The mailing lists part's records pass the audit census (AUD-9, R51); an address, a
 * subscription and an unsubscribe are kept as written, never changed and never removed, so an unsubscribe
 * stays with its address for ever (MSG-11; decision 47 of the plan).
 */
final class MailingListsCensusTest extends MailingListsTestCase
{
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
    }
}
