<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageState;
use App\Models\Broadcasts\Broadcast;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Services\Audit\AuditRecordNames;
use App\Support\Audit\RecordParent;
use Database\Fixtures\BroadcastFixture;
use Database\Fixtures\MailingListFixture;
use Illuminate\Support\Facades\DB;

/**
 * The audit trail names a message by its notification, or its broadcast, and its channel, under the person it
 * was for, never by its address (docs/design.md AUD-7, AUD-9).
 */
final class MessageNamesTest extends NotificationsTestCase
{
    public function test_a_message_is_named_by_its_notification_or_its_broadcast_and_its_channel_under_its_person(): void
    {
        $person = $this->people->person();
        $notice = $this->message($person, 'events.signReminder', Channel::Email, null);
        $ofBroadcast = $this->message($person, null, Channel::Text, $this->app->make(BroadcastFixture::class)->draft([$this->app->make(MailingListFixture::class)->subscribed()], [BroadcastChannel::Email]));
        $type = (new Message)->getAuditRecordType();

        $names = $this->app->make(AuditRecordNames::class)->of([$type => [$notice->public_id, $ofBroadcast->public_id], 'person' => [$person->public_id]]);

        $this->assertSame('Sign reminder by email', $names->name($type, $notice->public_id));
        $this->assertSame('Broadcast by text message', $names->name($type, $ofBroadcast->public_id));
        $this->assertEquals(new RecordParent('person', $person->public_id, $names->name('person', $person->public_id)), $names->parent($type, $notice->public_id));
    }

    /**
     * A message to a person, saved as a sending would save it.
     *
     * @param  Person  $person  Whom it was for.
     * @param  ?string  $notification  The notification's key; null for a broadcast's message.
     * @param  Channel  $channel  Its channel.
     * @param  ?Broadcast  $broadcast  The broadcast it was of; null for a notification.
     */
    private function message(Person $person, ?string $notification, Channel $channel, ?Broadcast $broadcast): Message
    {
        $message = new Message([
            'person_id' => $person->id,
            'notification_key' => $notification,
            'channel' => $channel,
            'address' => 'reader@example.org',
            'state' => MessageState::Sent,
            'state_changed_at' => now(),
            'sent_at' => now(),
            'parameters' => '{}',
            'dedupe_key' => $this->ids->next()->value,
            'test' => false,
            'broadcast_id' => $broadcast?->id,
        ]);
        DB::transaction(static fn (): bool => $message->save());

        return $message;
    }
}
