<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\GuardianshipRepository;
use App\Enums\NoShows\NoShowAppealStatus;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Models\Events\Event;
use App\Models\NoShows\NoShowAppeal;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Events\EventDays;
use App\Services\Events\EventRepository;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;

/**
 * The notices of an appeal of a no-show (docs/design.md EVT-22, MSG-2): that it was granted, by an excuse
 * of the no-show, so the missed class no longer counts; and that it was declined, without the admin's
 * reason. Each goes to the person and, while they are under 18, to each of their guardians of today. Each
 * is sent by a job pushed in the transaction that granted or declined the appeal, checks when it is sent
 * that the appeal still stands so, may not be switched off, as it is about the person's own registering
 * (NTF-3), and is sent once for an appeal: its cause is the appeal's public id. An appeal granted by
 * ending its block early is told by the notice of the block's end alone, and an appeal made tells nobody.
 */
final readonly class NoShowAppealNotices
{
    /** An appeal was granted. */
    public const string GRANTED = 'events.noShowAppealGranted';

    /** An appeal was declined. */
    public const string DECLINED = 'events.noShowAppealDeclined';

    /** How a class's day is written. */
    private const string DAY_FORMAT = 'l, F j';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['class' => 'Sample class', 'day' => 'Saturday, May 4'];

    /**
     * @param  Notifier  $notifier  Sends them.
     * @param  NoShowAppeals  $appeals  Where the appeal stands when it is sent.
     * @param  EventRepository  $events  The class's title and its meetings.
     * @param  EventDays  $days  The organization's day of a meeting.
     * @param  GuardianshipRepository  $guardianships  The guardians of today of a person under 18.
     * @param  NoShowAppealsTable  $table  Whether the appeals' records are there yet.
     */
    public function __construct(
        private Notifier $notifier,
        private NoShowAppeals $appeals,
        private EventRepository $events,
        private EventDays $days,
        private GuardianshipRepository $guardianships,
        private NoShowAppealsTable $table,
    ) {}

    /**
     * The notices, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $granted = 'Your appeal for {class} on {day} was granted. The missed class no longer counts against you.';
        $declined = 'Your appeal for {class} on {day} was declined.';

        return [
            self::entry(self::GRANTED, Wording::long('Your appeal for {class} was granted', $granted), Wording::short($granted)),
            self::entry(self::DECLINED, Wording::long('Your appeal for {class} was declined', $declined), Wording::short($declined)),
        ];
    }

    /**
     * Send one of the notices of an appeal, where it still stands as the notice says.
     *
     * @param  string  $key  {@see self::GRANTED} or {@see self::DECLINED}.
     * @param  string  $appealId  The appeal's public id.
     * @return bool Whether it was handed to the notifier: false for an appeal gone, and one that no longer stands so.
     *
     * @throws \LogicException For a key that is not one of the two.
     */
    public function send(string $key, string $appealId): bool
    {
        $wanted = match ($key) {
            self::GRANTED => NoShowAppealStatus::Granted,
            self::DECLINED => NoShowAppealStatus::Declined,
            default => throw new \LogicException("An appeal of a no-show sends no notice {$key}."),
        };
        $appeal = $this->table->isThere() ? NoShowAppeal::query()->where('public_id', $appealId)->first() : null;
        $registration = $appeal === null ? null : Registration::query()->whereKey($appeal->event_registration_id)->first();
        $person = $registration === null ? null : Person::query()->whereKey($registration->person_id)->first();
        if ($appeal === null || $registration === null || $person === null || $this->appeals->statusOf($appeal, $person, $registration) !== $wanted) {
            return false;
        }
        $event = Event::query()->whereKey($registration->event_id)->firstOrFail();
        $first = ($this->events->meetingsOf([$event])[$event->id] ?? [])[0] ?? null;
        $parameters = [
            'class' => $this->events->rulesOf($event)->title,
            'day' => $first === null ? 'a day still to be set' : $this->days->local($first->starts_at)->format(self::DAY_FORMAT),
        ];
        foreach ([$person, ...$this->guardianships->getGuardians($person)] as $each) {
            $this->notifier->send($key, new NotificationTarget(Recipient::person($each), $parameters), $key.'.'.$appeal->public_id);
        }

        return true;
    }

    /**
     * One notice's entry.
     *
     * @param  string  $key  Its key.
     * @param  Wording  $long  Its words for email.
     * @param  Wording  $short  Its words for a direct message.
     */
    private static function entry(string $key, Wording $long, Wording $short): NotificationEntry
    {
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
            defaults: [$long, $short],
            samples: self::SAMPLES,
        );
    }
}
