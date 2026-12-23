<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Capabilities\IncomingReply;
use App\Contracts\Capabilities\MessageReplies;
use App\Contracts\Capabilities\MessageReplyHandlers;
use App\Contracts\Capabilities\ReplyReceived;
use App\Contracts\People\GuardianshipRepository;
use App\Enums\Registrations\RegistrationMessageArrivedBy;
use App\Enums\Registrations\RegistrationMessageWrittenAs;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Registrations\RegistrationMessage;
use App\Services\Notifications\MessageRecords;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionMessageNotices;
use App\Support\ActedBy;
use App\Support\Api\RefusalResponse;
use Psr\Log\LoggerInterface;

/**
 * The replies people send to a notice of a message about a registration (EVT-46): the core's
 * handler of replies, given to a message transport that declares it receives replies. A reply names the notice
 * it answers by the reply token the notice carried or by the external id its transport answered for it, and is
 * placed in that notice's thread as its recipient's own message, a notice of a message to the whole class among
 * them (EVT-11), arrived as a reply, and told as a message from the portal is.
 *
 * A reply token or a chat thread is the authority to write as its recipient, so a reply is placed only where
 * it came from the address the notice went to, its recipient may still write about the registration, it is
 * not one a program sent, and the writer is under their limits. Anything else is not placed and is logged as
 * a warning, without its words. Each plugin is given a handler bound to itself, so a reference finds only a
 * message that plugin carried; a reply with nothing to name the notice it answers, such as a chat message sent
 * outside the thread of one, is answered with words the transport may send back where its channel can.
 */
final readonly class RegistrationReplies implements MessageReplies, MessageReplyHandlers
{
    /** What a sender is told of a reply that names no notice, as a chat message outside a thread. */
    public const string NOT_IN_THREAD = 'To answer a message about a class, reply in the thread under that message.';

    /** What a sender is told of a reply that could not be placed. */
    public const string NOT_PLACED = 'This reply could not be added to the conversation. Open the link in the message to write there.';

    /**
     * @param  MessageRecords  $records  The notice a reply answers.
     * @param  RegistrationMessages  $messages  The thread, and writes the reply into it.
     * @param  SessionInstructors  $instructors  Whether an instructor may still write about the class.
     * @param  GuardianshipRepository  $guardianships  Whether the recipient is a guardian of today of the person
     *                                                 registered.
     * @param  LoggerInterface  $log  The log.
     * @param  ?int  $pluginRecordId  The row key of the plugin that hands replies in to this handler; null for
     *                                the handler no plugin was given, which places nothing.
     */
    public function __construct(
        private MessageRecords $records,
        private RegistrationMessages $messages,
        private SessionInstructors $instructors,
        private GuardianshipRepository $guardianships,
        private LoggerInterface $log,
        private ?int $pluginRecordId = null,
    ) {}

    /**
     * Get the handler of one plugin's replies, which finds only messages that plugin carried.
     *
     * @param  int  $pluginRecordId  The plugin's row key.
     */
    #[\Override]
    public function getForPlugin(int $pluginRecordId): self
    {
        return clone ($this, ['pluginRecordId' => $pluginRecordId]);
    }

    /**
     * Receive one reply. The core receives it now or throws, so it never answers that it cannot receive it
     * now.
     *
     * @param  IncomingReply  $reply  The reply.
     */
    #[\Override]
    public function receive(IncomingReply $reply): ReplyReceived
    {
        if ($reply->reference === null) {
            $this->log->warning('A reply named no message it answers, and was not placed');

            return new ReplyReceived(false, self::NOT_IN_THREAD);
        }
        $notice = $this->pluginRecordId === null ? null : $this->records->answeredBy($reply->reference, [RegistrationMessageNotices::FROM_STUDENT, RegistrationMessageNotices::FROM_INSTRUCTOR, SessionMessageNotices::KEY], $this->pluginRecordId);
        $thread = $notice?->origin === null ? null : $this->messages->find($notice->origin);
        if ($notice === null || $thread === null || $notice->person_id === null) {
            $this->log->warning('A reply named a message that is not a notice of a thread, and was not placed');

            return new ReplyReceived(false, self::NOT_PLACED);
        }
        $context = ['messageId' => $notice->public_id, 'registrationMessageId' => $thread->public_id];
        if ($notice->address === null || ! hash_equals($notice->address, $reply->from)) {
            $this->log->warning('A reply came from an address its notice was not sent to, and was not placed', $context);

            return new ReplyReceived(false, self::NOT_PLACED);
        }
        if ($reply->automatic) {
            $this->log->info('A reply a program sent was dropped', $context);

            return new ReplyReceived(false);
        }
        $text = mb_substr(trim($reply->text), 0, RegistrationMessage::MOST_CHARACTERS);
        $registration = $this->messages->registrationOf($thread);
        $recipient = Person::query()->whereKey($notice->person_id)->first();
        $as = $recipient === null ? null : $this->writesAs($notice, $registration, $recipient);
        if ($text === '' || $recipient === null || $as === null) {
            $this->log->warning('A reply came from a person who may no longer write about the registration, or said nothing, and was not placed', $context);

            return new ReplyReceived(false, self::NOT_PLACED);
        }
        $written = $this->messages->write($registration, ActedBy::person($recipient), $as, $text, RegistrationMessageArrivedBy::Reply, $notice, max(0, $reply->attachmentsDropped));
        if (! $written instanceof RegistrationMessage) {
            $refusal = $written instanceof RefusalResponse ? $written->refusal : $written;
            $this->log->warning('A reply was refused, and was not placed', [...$context, 'code' => $refusal->code->value]);

            return new ReplyReceived(false, self::NOT_PLACED);
        }

        return new ReplyReceived(true);
    }

    /**
     * What the recipient of a notice writes as now: an instructor still named on the class, for a notice of a
     * message from the person's side; the person, a guardian of today or whoever registered them, for one from
     * an instructor; null for anyone who may not write now.
     *
     * @param  Message  $notice  The notice the reply answers.
     * @param  Registration  $registration  The registration.
     * @param  Person  $recipient  Who the notice went to.
     */
    private function writesAs(Message $notice, Registration $registration, Person $recipient): ?RegistrationMessageWrittenAs
    {
        if ($notice->notification_key === RegistrationMessageNotices::FROM_STUDENT) {
            return $this->instructors->canMessage($recipient->id, $registration->session_id) ? RegistrationMessageWrittenAs::Instructor : null;
        }
        if ($recipient->id === $registration->person_id) {
            return RegistrationMessageWrittenAs::Student;
        }
        $person = Person::query()->whereKey($registration->person_id)->first();
        foreach ($person === null ? [] : $this->guardianships->getGuardians($person) as $guardian) {
            if ($guardian->id === $recipient->id) {
                return RegistrationMessageWrittenAs::Guardian;
            }
        }

        return $registration->registered_by_person_id === $recipient->id ? RegistrationMessageWrittenAs::Registrar : null;
    }
}
