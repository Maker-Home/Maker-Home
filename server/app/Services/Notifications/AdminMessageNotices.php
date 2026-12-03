<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Models\People\Person;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;

/**
 * The notice of a message an admin wrote to a person (docs/design.md ADM-2, MSG-8, NTF-3, SEC-14):
 * `person.messageFromAdmin`, to the person, by email and chat direct message, on the channels they chose. It
 * may not be switched off, so at least one channel stays on (NTF-3). The message's words are a value a person
 * typed, so an address nobody confirmed is given the neutral line in their place. It names the sender by
 * display name, "An admin" for an integration key, and carries no link, no secret and no address of either.
 * Its origin is the message's public id, so the notifier sends once for it and its deliveries are read by
 * it (MSG-8). A notice alike to one sent to the same address the same day is dropped by the notifier (NTF-7),
 * so a second message of the same words in a day tells the person once.
 */
final readonly class AdminMessageNotices
{
    /** The notification's key. */
    public const string KEY = 'person.messageFromAdmin';

    /** Who a message an integration key wrote is from. */
    private const string AN_ADMIN = 'An admin';

    /** The made-up values the previews are filled with. */
    private const array SAMPLES = ['name' => 'Sample Person', 'sender' => 'Sample Admin', 'organization' => 'Organization name', 'message' => 'Your locker is ready. Come by the front desk for the key.'];

    /**
     * @param  Notifier  $notifier  Sends the notice.
     * @param  AdminMessages  $messages  The message and its person.
     * @param  SettingsReader  $settings  The organization's name.
     */
    public function __construct(
        private Notifier $notifier,
        private AdminMessages $messages,
        private SettingsReader $settings,
    ) {}

    /**
     * The notification, as the catalogue of notifications holds it.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $subject = '{sender} wrote to you';
        $body = "Hello {name}. {sender} of {organization} wrote:\n\n{message}";

        return [new NotificationEntry(
            key: self::KEY,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: self::SAMPLES,
            secretParameters: [],
            typedParameters: ['name' => 'there', 'sender' => 'Someone', 'message' => 'A message from an admin is waiting.'],
            alwaysCarried: [],
            takesReplies: false,
        )];
    }

    /**
     * Tell the person of a message written to them.
     *
     * @param  string  $messageId  The message's public id.
     * @return bool Whether it was handed to the notifier: false for a message gone.
     */
    public function send(string $messageId): bool
    {
        $message = $this->messages->find($messageId);
        if ($message === null) {
            return false;
        }
        $to = $this->messages->personOf($message);
        $writer = $message->written_by_person_id === null ? null : Person::query()->whereKey($message->written_by_person_id)->first();
        $this->notifier->send(self::KEY, new NotificationTarget(Recipient::person($to), [
            'name' => $to->display_name,
            'sender' => $writer->display_name ?? self::AN_ADMIN,
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'message' => $message->text,
        ]), $message->public_id);

        return true;
    }
}
