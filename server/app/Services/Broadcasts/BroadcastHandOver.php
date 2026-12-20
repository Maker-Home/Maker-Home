<?php

declare(strict_types=1);

namespace App\Services\Broadcasts;

use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\NamedLock;
use App\Contracts\Notifications\SuppressionList;
use App\Contracts\Notifications\TextConsents;
use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\Broadcasts\BroadcastStatus;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\MessageChannel;
use App\Enums\MailingLists\MailingListType;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageState;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\Broadcasts\Broadcast;
use App\Models\MailingLists\MessageAddress;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Services\MailingLists\ListSubscriptions;
use App\Services\MailingLists\MailingListRecipients;
use App\Services\MailingLists\SubscriptionLinks;
use App\Services\Notifications\MessageDelivery;
use App\Services\Notifications\MessageRecords;
use App\Services\Notifications\MessageTransports;
use App\Services\Notifications\QueuedJobTries;
use App\Services\Notifications\TextHours;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\Broadcasts\OneClickUrls;
use App\Support\Notifications\Destination;
use App\Support\Notifications\KeptContent;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * Hands one message of a broadcast to its transport, once (docs/design.md MSG-4, MSG-5, MSG-8, MSG-9, NTF-7,
 * R101): the worker's half of a send, and the whole of a test.
 *
 * Under the lock every message is handed over under ({@see MessageDelivery::LOCK}), taken without waiting,
 * the message is read again and handed over only while it still waits, and what the transport answered is
 * written to its record before the lock is let go; its public id is the idempotency key the transport is
 * given, so a try again never sends twice. A run that finds the lock held leaves it to the run that holds it.
 *
 * Each recipient is checked again at the hand-over: nothing more goes once the send was canceled; an email
 * goes only while its address is on the do-not-send list nowhere and is still sent one of the broadcast's
 * lists; a text goes only to the number its person may be texted at now, and only in the decent hours. A
 * message that is not to go is marked failed. An email's link to manage subscriptions is made here, in the
 * worker, so its secret is in that email and its transport's one-click address alone, and the link is
 * named on the recipient's row, so an unsubscribe from it is told to the broadcast.
 *
 * What the transport cannot take now, and a text that meets the end of the decent hours, waits for the
 * job's next try ({@see MessageNotYetSent}), and on its last try is marked failed. A test is never tried
 * again: it answers what happened.
 */
final readonly class BroadcastHandOver
{
    /**
     * @param  MessageRecords  $records  The record of messages.
     * @param  MessageTransports  $transports  The transport that carries it.
     * @param  NamedLock  $locks  The lock a message is handed over under.
     * @param  BroadcastRepository  $broadcasts  The broadcast and its lists.
     * @param  BroadcastWords  $words  What the message says.
     * @param  BroadcastRecipients  $recipients  The row the link an email carried is named on.
     * @param  SubscriptionLinks  $subscriptionLinks  Makes the link to manage subscriptions.
     * @param  SinglePurposeLinkService  $links  The id of the link made.
     * @param  OneClickUrls  $oneClick  The one-click unsubscribe address.
     * @param  ListSubscriptions  $subscriptions  Whether an address is still sent a list.
     * @param  MailingListRecipients  $listRecipients  Whether an address's person is in a computed list's set now.
     * @param  SuppressionList  $doNotSend  The addresses nothing goes to.
     * @param  TextConsents  $texts  The number a person may be texted at now.
     * @param  TextHours  $hours  The decent hours.
     * @param  QueuedJobTries  $tries  Whether the job has a try left.
     * @param  LoggerInterface  $log  The log, which carries no address, number or word of the message.
     */
    public function __construct(
        private MessageRecords $records,
        private MessageTransports $transports,
        private NamedLock $locks,
        private BroadcastRepository $broadcasts,
        private BroadcastWords $words,
        private BroadcastRecipients $recipients,
        private SubscriptionLinks $subscriptionLinks,
        private SinglePurposeLinkService $links,
        private OneClickUrls $oneClick,
        private ListSubscriptions $subscriptions,
        private MailingListRecipients $listRecipients,
        private SuppressionList $doNotSend,
        private TextConsents $texts,
        private TextHours $hours,
        private QueuedJobTries $tries,
        private LoggerInterface $log,
    ) {}

    /**
     * Hand a message of a send over, as its job does.
     *
     * @param  string  $messageId  The message's public id.
     *
     * @throws MessageNotYetSent When it cannot be handed over now and the job has a try left.
     */
    public function handOver(string $messageId): void
    {
        $lock = MessageDelivery::LOCK.$messageId;
        if (! $this->locks->acquireForSession($lock, 0)) {
            $this->log->info('Another run is handing a message of a broadcast over', ['messageId' => $messageId]);

            return;
        }
        try {
            $message = $this->records->find($messageId);
            if ($message === null || $message->state !== MessageState::Waiting || $message->broadcast_id === null) {
                return;
            }
            $broadcast = $this->broadcasts->findByKey($message->broadcast_id) ?? throw new \LogicException('A message of a broadcast names a broadcast on record.');
            $refused = $this->deliver($message, $broadcast, false);
            if ($refused instanceof MessageNotYetSent) {
                if (! $this->tries->onLastTry()) {
                    throw $refused;
                }
                $this->records->markFailed($message, null);
                $this->log->warning('A message of a broadcast could not be handed over before its last try, and was marked failed', ['messageId' => $messageId, 'broadcastId' => $broadcast->public_id]);
            }
        } finally {
            $this->locks->releaseForSession($lock);
        }
    }

    /**
     * Hand a test over, at once, under its lock.
     *
     * @param  Message  $message  The test, recorded and waiting.
     * @param  Broadcast  $broadcast  Its broadcast.
     * @return true|Refusal A refusal with code `channelUnsupported` when no transport carries it or the
     *                      transport refused the recipient, or no page can be linked to; `unavailable`
     *                      when the transport could not take it now.
     */
    public function handOverTest(Message $message, Broadcast $broadcast): true|Refusal
    {
        $lock = MessageDelivery::LOCK.$message->public_id;
        if (! $this->locks->acquireForSession($lock, 0)) {
            return new Refusal(RefusalCode::Unavailable, 'The test could not be sent now. Try again shortly.', 'Another run is handing the test over.');
        }
        try {
            $outcome = $this->deliver($message, $broadcast, true);
        } finally {
            $this->locks->releaseForSession($lock);
        }
        if ($outcome instanceof MessageNotYetSent) {
            return new Refusal(RefusalCode::Unavailable, 'The test could not be sent now. Try again shortly.', 'The message transport could not take the test now.');
        }

        return $outcome;
    }

    /**
     * Check the recipient again, make the message and hand it to its transport, under the message's lock.
     *
     * @param  Message  $message  The message, as it was read under the lock.
     * @param  Broadcast  $broadcast  Its broadcast.
     * @param  bool  $test  Whether it is a test, which is checked for nothing and tried once.
     * @return true|Refusal|MessageNotYetSent True when it was handed over; a refusal, with the message marked
     *                                        failed, when it is not to go or the transport refused it;
     *                                        what to throw to try it again when it cannot go now.
     */
    private function deliver(Message $message, Broadcast $broadcast, bool $test): true|Refusal|MessageNotYetSent
    {
        $channel = BroadcastChannel::ofChannel($message->channel);
        $context = ['messageId' => $message->public_id, 'broadcastId' => $broadcast->public_id, 'channel' => $message->channel->value];
        if (! $test) {
            $reason = $this->reasonNotToGo($message, $broadcast, $channel);
            if ($reason instanceof MessageNotYetSent) {
                return $reason;
            }
            if ($reason !== null) {
                $this->records->markFailed($message, null);
                $this->log->info('A message of a broadcast was not handed over: '.$reason, $context);

                return new Refusal(RefusalCode::ChannelUnsupported, 'This message is not to be sent.', $reason);
            }
        }
        $destination = new Destination($message->address, $message->destination, $message->channel->carriedAs() === MessageChannel::Chat ? $message->plugin_id : null);
        $handed = $this->transports->for($message->channel, $destination);
        if ($handed === null) {
            if ($test) {
                $this->records->markFailed($message, null);

                return new Refusal(RefusalCode::ChannelUnsupported, 'No transport in use carries this message.', 'No message transport in use carries the channel.');
            }

            return new MessageNotYetSent('No transport carries the message now.');
        }
        $version = $message->channel->carries();
        $body = $version->hasSubject() ? $broadcast->body : $broadcast->short_body;
        if ($body === null) {
            $this->records->markFailed($message, null);

            return new Refusal(RefusalCode::ChannelUnsupported, 'This version of the broadcast is not written.', 'The broadcast has no version for the channel.');
        }
        $unsubscribe = null;
        $managePage = null;
        if ($message->channel === Channel::Email) {
            $needed = array_keys($this->words->settingsNeeded());
            $link = $needed === [] ? $this->subscriptionLinks->manageLink((string) $message->address) : null;
            if ($link === null) {
                $this->records->markFailed($message, null);
                $this->log->warning('A message of a broadcast was not handed over: a setting an email of a broadcast needs is empty', [...$context, 'settings' => $needed]);

                return new Refusal(RefusalCode::ChannelUnsupported, 'An email of a broadcast needs settings that are not set: the postal address and the website\'s address.', 'A setting an email of a broadcast needs is empty.');
            }
            $managePage = $link['page'];
            $unsubscribe = $this->oneClick->for($link['secret']);
            $linkId = $this->links->linkIdOfSecret(SinglePurposeLinkType::ManageSubscriptions, $link['secret']);
            if (! $test && $linkId !== null) {
                $this->recipients->carried($message->id, $linkId->value);
            }
        }
        // A test of the short version by a direct message reads as a post does.
        $text = $this->words->message($channel ?? BroadcastChannel::ChatChannel, $version->hasSubject() ? $broadcast->subject : null, $body, $managePage);
        // The record keeps the same text with the words that stand for the recipient's own link in place of the
        // link to manage their subscriptions, which is built from their single-purpose secret (MSG-5, MSG-8).
        $keptText = $this->words->message($channel ?? BroadcastChannel::ChatChannel, $version->hasSubject() ? $broadcast->subject : null, $body, null);
        $kept = new KeptContent($keptText->subject, $keptText->text);
        $recipient = $message->destination !== null ? MessageRecipient::destination($message->destination) : MessageRecipient::person((string) $message->address);
        $sent = $handed->transport->send(new OutgoingMessage($message->public_id, $message->channel->carriedAs(), $recipient, $text->subject, $text->text, null, $unsubscribe));
        $recordId = (int) $handed->plugin->recordId;
        if ($sent instanceof Refusal) {
            $context = [...$context, 'pluginId' => $handed->plugin->id->value, 'code' => $sent->code->value];
            if ($sent->code === RefusalCode::Unavailable && ! $test) {
                $this->log->warning('A transport could not take a message of a broadcast now; it waits to be tried again', $context);

                return new MessageNotYetSent('A transport could not take the message now.');
            }
            $this->records->markFailed($message, $recordId, $kept);
            $this->log->warning('A transport refused a message of a broadcast', [...$context, 'why' => $sent->devMessage]);

            return $sent->code === RefusalCode::Unavailable
                ? $sent
                : new Refusal(RefusalCode::ChannelUnsupported, 'The transport refused the recipient.', 'The message transport refused the recipient.');
        }
        $this->records->markSent($message, $recordId, $sent, $kept);
        $this->log->info('Message of a broadcast sent', [...$context, 'pluginId' => $handed->plugin->id->value]);

        return true;
    }

    /**
     * Why a message of a send is not to go now, asked again at the hand-over.
     *
     * @param  Message  $message  The message.
     * @param  Broadcast  $broadcast  Its broadcast.
     * @param  ?BroadcastChannel  $channel  Its channel.
     * @return string|MessageNotYetSent|null Why it is not to go at all; what to throw where it may go later,
     *                                       a text outside the decent hours; null where it goes now.
     */
    private function reasonNotToGo(Message $message, Broadcast $broadcast, ?BroadcastChannel $channel): string|MessageNotYetSent|null
    {
        if ($broadcast->status() === BroadcastStatus::Canceled) {
            return 'the send was canceled';
        }
        if ($channel === BroadcastChannel::Email) {
            $address = (string) $message->address;
            if ($this->doNotSend->listSuppressed([$address]) !== []) {
                return 'the address is on the do-not-send list';
            }
            $record = $this->subscriptions->findAddress($address);
            if ($record !== null && ! $this->stillSentOneOf($broadcast, $record)) {
                return 'the address is no longer sent any of the broadcast\'s lists';
            }
        }
        if ($channel === BroadcastChannel::Text) {
            $person = $message->person_id === null ? null : Person::query()->whereKey($message->person_id)->first();
            if ($person === null || $this->texts->findNumber($person) !== $message->address) {
                return 'the person may no longer be texted at the number';
            }
            if (! $this->hours->decentNow()) {
                return new MessageNotYetSent('A text waits for the decent hours.');
            }
        }

        return null;
    }

    /**
     * Whether an address on record is still sent at least one of the broadcast's lists: a subscribed list it is
     * subscribed to, or a computed list a person the address is for is in the set of now and that the
     * address did not leave.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  MessageAddress  $address  The address.
     */
    private function stillSentOneOf(Broadcast $broadcast, MessageAddress $address): bool
    {
        $people = null;
        foreach ($this->broadcasts->listsOf($broadcast) as $list) {
            $inSet = false;
            if ($list->type === MailingListType::Computed) {
                $people ??= $this->listRecipients->peopleAt($address);
                $inSet = $this->listRecipients->anyInSet($list, $people);
            }
            if ($this->subscriptions->isOn($list, $address, $inSet)) {
                return true;
            }
        }

        return false;
    }
}
