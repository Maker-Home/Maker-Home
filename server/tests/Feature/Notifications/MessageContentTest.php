<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\Notifier;
use App\Enums\Catalogue\Permission;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Services\Broadcasts\BroadcastWords;
use App\Services\Notifications\CatalogueNotifier;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\PeopleSets\PeopleSetChoice;
use Tests\Feature\Broadcasts\BroadcastsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\TableText;

/**
 * What a message keeps of what it said (docs/design.md MSG-8, LOG-3, SEC-32): the subject and the text as they
 * were handed to the transport, filled in a second time with each secret parameter written as its name, so the
 * link's own secret is in the message that went and in no kept row; a message of a broadcast keeps its text
 * with the words that stand for the recipient's own link in place of the link to manage their subscriptions,
 * whose secret no kept row holds, and reads as from whoever ordered its send; a message a transport refused
 * keeps what it said, and one no transport was handed keeps nothing. A secret handed under a name the
 * notification does not call secret is refused before anything is sent or kept.
 */
final class MessageContentTest extends BroadcastsTestCase
{
    public function test_a_notice_keeps_its_subject_and_text_as_sent_with_a_secret_written_as_its_name(): void
    {
        [$person, $address] = $this->knownMember();
        $entry = $this->notice();
        $secret = 'https://example.org/link/'.bin2hex(random_bytes(16));

        $this->send($entry, $person, $secret);

        $carried = $this->outbox->to($address);
        $this->assertCount(1, $carried);
        $this->assertStringContainsString($secret, $carried[0]->text, 'The message that went carries the link.');
        $message = $this->stored(Message::class)->where('notification_key', $entry->key)->sole();
        $this->assertSame(['About '.$person->display_name, 'Hello '.$person->display_name.'. Open [link].'], [$message->subject, $message->body]);
        $this->assertTrue(TableText::anyHolds(['messages'], 'Open [link].'), 'The kept text is where the secret would be.');
        $this->assertFalse(TableText::anyHolds(['messages', 'audit_entries', 'audit_sensitive_values'], substr($secret, -32)), 'No kept row holds the link\'s secret.');
    }

    public function test_a_secret_handed_under_a_name_the_entry_does_not_call_secret_is_refused_and_nothing_is_kept(): void
    {
        [$person] = $this->knownMember();
        $entry = $this->notice();

        $this->expectExceptionObject(new \LogicException("The notification {$entry->key} is handed secrets it does not declare secret: name."));
        try {
            $this->actors->actingAs(FakeActorContext::job('queuedJob:notifications'), function () use ($entry, $person): bool {
                $this->app->make(Notifier::class)->send($entry->key, new NotificationTarget(Recipient::person($person), [], ['name' => 'secret-'.bin2hex(random_bytes(8))]), 'content-'.bin2hex(random_bytes(8)));

                return true;
            });
        } finally {
            $this->assertSame(0, $this->stored(Message::class)->where('notification_key', $entry->key)->count());
        }
    }

    public function test_a_message_a_transport_refused_keeps_what_it_said(): void
    {
        [$person, $address] = $this->knownMember();
        $entry = $this->notice();
        $this->outbox->refused[] = $address;

        $this->send($entry, $person, 'https://example.org/link/'.bin2hex(random_bytes(16)));

        $message = $this->stored(Message::class)->where('notification_key', $entry->key)->where('channel', Channel::Email->value)->sole();
        $this->assertSame(['failed', 'Hello '.$person->display_name.'. Open [link].'], [$message->state->value, $message->body]);
    }

    public function test_a_broadcast_s_message_keeps_its_text_without_the_manage_link_and_reads_as_from_who_ordered_its_send(): void
    {
        [$member, $address] = $this->knownMember();
        [$admin, $as] = $this->signedIn([...self::ADMIN, Permission::MessagesMessageView, Permission::MembersPersonView]);
        $broadcast = $this->broadcasts->draft([$this->lists->computed(new PeopleSetChoice(PeopleSetKey::GoodStanding))]);

        $this->callOperationFromRead('POST', '/api/v1/broadcasts/'.$broadcast->public_id.'/send', ['sendAt' => null], $as)->assertStatus(202);
        $this->tick();
        $this->work($broadcast);

        $text = $this->outbox->to($address)[0]->text;
        $this->assertSame(1, preg_match('/\?secret=([A-Za-z0-9_-]+)/', $text, $found), 'The email carries its manage link.');
        $message = $this->stored(Message::class)->where('broadcast_id', $broadcast->id)->where('address', $address)->sole();
        $this->assertStringContainsString(BroadcastWords::MANAGE_LINE.' '.BroadcastWords::PREVIEW_LINK, (string) $message->body, 'The kept text names the recipient\'s own link in its destination.');
        $this->assertFalse(TableText::anyHolds(['messages', 'audit_sensitive_values'], $found[1] ?? ''), 'No kept row holds the manage link\'s secret.');
        $row = $this->callOperation('GET', '/api/v1/messages/'.$message->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('source', 'broadcast')->assertJsonPath('from.id', $admin->public_id)->assertJsonPath('person.id', $member->public_id);
        $this->assertSame($message->body, $row->json('body'));
    }

    public function test_a_message_no_transport_was_handed_keeps_nothing(): void
    {
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list);
        [, $as] = $this->signedIn(self::ADMIN);
        $broadcast = $this->broadcasts->ordered($this->broadcasts->draft([$list]), now()->toImmutable());
        $this->tick();

        $this->callOperationFromRead('POST', '/api/v1/broadcasts/'.$broadcast->public_id.'/cancelSend', headers: $as)->assertStatus(200);
        $this->work($broadcast);

        $this->assertSame([['failed', null, null]], array_map(static fn (Message $message): array => [$message->state->value, $message->subject, $message->body], $this->messagesOf($broadcast)));
    }

    /**
     * A notice of the test's own to a person, by email, with a secret link.
     */
    private function notice(): NotificationEntry
    {
        $entry = new NotificationEntry(
            key: 'test.content'.ucfirst(strtr(bin2hex(random_bytes(6)), '0123456789', 'ghijklmnop')),
            hook: null,
            receivers: null,
            audience: Audience::Person,
            group: NotificationGroup::MembershipAndAccount,
            channels: [Channel::Email],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long('About {name}', 'Hello {name}. Open {link}.')],
            samples: ['name' => 'Sample Person', 'link' => 'https://example.org/sample'],
            secretParameters: ['link'],
        );
        $this->app->make(NotificationCatalogue::class)->declare($entry);
        $this->swap(Notifier::class, $this->app->make(CatalogueNotifier::class));

        return $entry;
    }

    /**
     * Send the notice to a person, as a job does.
     *
     * @param  NotificationEntry  $entry  The notice.
     * @param  Person  $person  Whom.
     * @param  string  $link  The secret link.
     */
    private function send(NotificationEntry $entry, Person $person, string $link): void
    {
        $this->actors->actingAs(FakeActorContext::job('queuedJob:notifications'), function () use ($entry, $person, $link): bool {
            $this->app->make(Notifier::class)->send($entry->key, new NotificationTarget(Recipient::person($person), ['name' => $person->display_name], ['link' => $link]), 'content-'.bin2hex(random_bytes(8)));

            return true;
        });
    }
}
