<?php

declare(strict_types=1);

namespace App\Services\SessionRequests;

use App\Contracts\Notifications\Notifier;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageSource;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Models\People\Person;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;

/**
 * The notice of a message about a class suggestion (docs/design.md EVT-17, EVT-46, NTF-3): a message from a steward
 * or an admin tells the person who suggested it, `sessionRequest.messageFromSteward`, carrying the message itself,
 * since the person reads the thread nowhere else. Nobody is told of their own message.
 *
 * It goes by email and chat direct message, on the channels the person chose, and may not be switched off, as a
 * registration's thread may not, so the person never misses a steward's word. No address or number of the writer
 * is in it. Its origin is the message's public id, so the messages a message sent are read by it (MSG-8), and the
 * notifier sends nothing twice for it.
 */
final readonly class SessionRequestMessageNotices
{
    /** A message from a steward or an admin, to the person who suggested the class. */
    public const string FROM_STEWARD = 'sessionRequest.messageFromSteward';

    /** The made-up values the previews are filled with. */
    private const array SAMPLES = ['name' => 'Sample Person', 'sender' => 'Another Person', 'suggestion' => 'Resin casting', 'message' => 'Could the class use the small vacuum chamber?'];

    /**
     * @param  Notifier  $notifier  Sends the notice.
     * @param  SessionRequestMessages  $messages  The message and its suggestion.
     */
    public function __construct(
        private Notifier $notifier,
        private SessionRequestMessages $messages,
    ) {}

    /**
     * The notice, as the catalogue of notifications holds it.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::entry(self::FROM_STEWARD, MessageSource::Admin, '{sender} wrote about your suggestion {suggestion}',
                "Hello {name}. {sender} wrote about the class you suggested, {suggestion}:\n\n{message}"),
        ];
    }

    /**
     * Tell the person who suggested the class of a message, as the part's comment says.
     *
     * @param  string  $messageId  The message's public id.
     * @return bool Whether it was handed to the notifier: false for a message gone, and one that tells nobody.
     */
    public function send(string $messageId): bool
    {
        $message = $this->messages->find($messageId);
        if ($message === null) {
            return false;
        }
        $request = $this->messages->requestOf($message);
        $person = Person::query()->whereKey($request->person_id)->first();
        if ($person === null || $person->id === $message->written_by_person_id) {
            return false;
        }
        $writer = $message->written_by_person_id === null ? null : Person::query()->whereKey($message->written_by_person_id)->first();
        $this->notifier->send(self::FROM_STEWARD, new NotificationTarget(Recipient::person($person), [
            'name' => $person->display_name,
            'sender' => $writer->display_name ?? 'An admin',
            'suggestion' => (string) $request->suggested_name,
            'message' => $message->text,
        ]), $message->public_id);

        return true;
    }

    /**
     * An entry: to a person, by email and chat direct message, not to be switched off, and sent each time it is
     * written, since the same words twice in a thread are two messages (NTF-7).
     *
     * @param  string  $key  Its key.
     * @param  MessageSource  $source  Who wrote what it carries (MSG-8).
     * @param  string  $subject  The long version's subject.
     * @param  string  $body  The body of both versions.
     */
    private static function entry(string $key, MessageSource $source, string $subject, string $body): NotificationEntry
    {
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $subject.' '.$body, $named);

        return new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            group: NotificationGroup::ClassesAndEvents,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: array_intersect_key(self::SAMPLES, array_flip($named[1])),
            alwaysCarried: ['message'],
            source: $source,
            sentEachTime: true,
        );
    }
}
