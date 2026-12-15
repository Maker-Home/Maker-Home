<?php

declare(strict_types=1);

namespace App\Services\SessionRequests;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageSource;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\SessionRequests\SessionRequestMessageWrittenAs;
use App\Models\People\Person;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;

/**
 * The notices of a message about a class suggestion (docs/design.md EVT-17, EVT-46, NTF-3): a message from the
 * person who suggested it tells each steward of its area now, `sessionRequest.messageFromMember`, with the link to
 * the thread on the Suggestions tab of Class demand; a message from a steward or an admin tells the person who
 * suggested it, `sessionRequest.messageFromSteward`, with the link to the thread on the portal's Classes page.
 * Nobody is told of their own message.
 *
 * Each goes by email and chat direct message, on the channels the recipient chose, and may not be switched off,
 * as a registration's thread may not, so neither side misses the other's answer. No address or number of either
 * side is in a notice. The origin of each is the message's public id, so the messages a message sent are read by
 * it (MSG-8), and the notifier sends nothing twice for it.
 */
final readonly class SessionRequestMessageNotices
{
    /** A message from the person who suggested the class, to the stewards. */
    public const string FROM_MEMBER = 'sessionRequest.messageFromMember';

    /** A message from a steward or an admin, to the person who suggested the class. */
    public const string FROM_STEWARD = 'sessionRequest.messageFromSteward';

    /** The path of the thread on the Suggestions tab of Class demand, before the suggestion's id. */
    public const string ADMIN_PATH = '/admin/demand/suggestions/';

    /** The path of the thread on the portal's Classes page, before the suggestion's id. */
    public const string PORTAL_PATH = '/portal/classes/suggestions/';

    /** The made-up values the previews are filled with. */
    private const array SAMPLES = ['name' => 'Sample Person', 'sender' => 'Another Person', 'suggestion' => 'Resin casting', 'message' => 'Could the class use the small vacuum chamber?', 'link' => 'https://members.example.org/portal/classes/suggestions/Pn7Ks2RvXb4LqW9cTm3HzJ/messages'];

    /**
     * @param  Notifier  $notifier  Sends each notice.
     * @param  SessionRequestMessages  $messages  The message and its suggestion.
     * @param  SessionRequestStewards  $stewards  The stewards of the suggestion's area now.
     * @param  SettingsReader  $settings  The frontend's address.
     */
    public function __construct(
        private Notifier $notifier,
        private SessionRequestMessages $messages,
        private SessionRequestStewards $stewards,
        private SettingsReader $settings,
    ) {}

    /**
     * The two, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::entry(self::FROM_MEMBER, MessageSource::Member, '{sender} wrote about the class {suggestion}',
                "Hello {name}. {sender}, who suggested the class {suggestion}, wrote:\n\n{message}\n\nRead it and reply: {link}"),
            self::entry(self::FROM_STEWARD, MessageSource::Admin, '{sender} wrote about your suggestion {suggestion}',
                "Hello {name}. {sender} wrote about the class you suggested, {suggestion}:\n\n{message}\n\nRead it and reply: {link}"),
        ];
    }

    /**
     * Tell whoever a message tells, as the part's comment says.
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
        $writer = $message->written_by_person_id === null ? null : Person::query()->whereKey($message->written_by_person_id)->first();
        $sender = $writer->display_name ?? 'An admin';
        $suggestion = (string) $request->suggested_name;
        $told = false;
        if ($message->written_as === SessionRequestMessageWrittenAs::Member) {
            foreach ($this->stewards->of($request) as $steward) {
                if ($steward->id === $message->written_by_person_id) {
                    continue;
                }
                $this->notifier->send(self::FROM_MEMBER, new NotificationTarget(Recipient::person($steward), [
                    'name' => $steward->display_name,
                    'sender' => $sender,
                    'suggestion' => $suggestion,
                    'message' => $message->text,
                    'link' => $this->link(self::ADMIN_PATH.$request->public_id.'/messages'),
                ]), $message->public_id);
                $told = true;
            }

            return $told;
        }
        $person = Person::query()->whereKey($request->person_id)->first();
        if ($person === null || $person->id === $message->written_by_person_id) {
            return false;
        }
        $this->notifier->send(self::FROM_STEWARD, new NotificationTarget(Recipient::person($person), [
            'name' => $person->display_name,
            'sender' => $sender,
            'suggestion' => $suggestion,
            'message' => $message->text,
            'link' => $this->link(self::PORTAL_PATH.$request->public_id.'/messages'),
        ]), $message->public_id);

        return true;
    }

    /**
     * A page of the frontend by its path; empty while no frontend's address is set, so no notice carries a
     * link that opens nothing (SLK-8).
     *
     * @param  string  $path  The page's path.
     */
    private function link(string $path): string
    {
        $frontend = rtrim($this->settings->text(SystemSettings::FRONTEND_URL), '/');

        return $frontend === '' ? '' : $frontend.$path;
    }

    /**
     * One of the two entries: to a person, by email and chat direct message, not to be switched off, and sent
     * each time it is written, since the same words twice in a thread are two messages (NTF-7).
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
            alwaysCarried: ['link'],
            source: $source,
            sentEachTime: true,
        );
    }
}
