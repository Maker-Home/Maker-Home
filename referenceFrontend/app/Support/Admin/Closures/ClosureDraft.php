<?php

declare(strict_types=1);

namespace App\Support\Admin\Closures;

use App\ApiClient\AnnouncementWebsiteVisibility;
use App\ApiClient\ClosureEventAction;
use App\Http\Controllers\Admin\Announcements\AnnouncementInput;
use App\Support\Admin\FormInput;
use Illuminate\Http\Request;

/**
 * A closure as the pages that declare it carry it from one to the next (docs/design.md EVT-27): the
 * period as typed, From and Until each a date and a time where the organization is, the reason, the
 * announcement's fields as the New announcement form names them ({@see AnnouncementInput}), and the choice
 * for each event of the period by its id. Each page sends all of it again as hidden fields of its form, so
 * nothing is kept in the session or put in an address. An event with no
 * choice sent is kept; a choice that is not one of the three is read as Keep.
 */
final readonly class ClosureDraft
{
    /** The choice that leaves an event as it is, which the server is never sent. */
    public const string KEEP = 'keep';

    /** The fields the period's page asks, as the operation names them. */
    public const array PERIOD_FIELDS = ['startsAt', 'endsAt', 'reason'];

    /** The group of fields that holds the choice for each event, by its id. */
    public const string CHOICES = 'choices';

    /** The button that sets every row at once, and the choice it sets. */
    public const string ALL = 'all';

    /**
     * @param  string  $startsAt  From, as the date-and-time field sent it.
     * @param  string  $endsAt  Until, as the date-and-time field sent it.
     * @param  string  $reason  The reason.
     * @param  AnnouncementInput  $announcement  The announcement's fields, as typed and ticked; its own period and
     *                                           key are not its own, but the closure's.
     * @param  array<string, string>  $choices  The choice for each event, by its id: keep, cancel or askInstructor.
     */
    public function __construct(
        public string $startsAt = '',
        public string $endsAt = '',
        public string $reason = '',
        public AnnouncementInput $announcement = new AnnouncementInput('', '', '', '', '', AnnouncementWebsiteVisibility::SignedIn, [], [], [], ''),
        public array $choices = [],
    ) {}

    /**
     * The closure as a page's form sent it.
     *
     * @param  Request  $request  The form.
     */
    public static function from(Request $request): self
    {
        $choices = [];
        foreach (FormInput::named($request, self::CHOICES) as $eventId => $choice) {
            if (preg_match('/^[A-Za-z0-9]{22,64}$/', $eventId) === 1) {
                $choices[$eventId] = self::choice($choice);
            }
        }

        return new self(
            FormInput::text($request, 'startsAt'),
            FormInput::text($request, 'endsAt'),
            FormInput::text($request, 'reason'),
            AnnouncementInput::fromFields($request->request->all()),
            $choices,
        );
    }

    /**
     * The same closure with its announcement in place of the one it carried.
     *
     * @param  AnnouncementInput  $announcement  The announcement.
     */
    public function withAnnouncement(AnnouncementInput $announcement): self
    {
        return new self($this->startsAt, $this->endsAt, $this->reason, $announcement, $this->choices);
    }

    /**
     * Whether the announcement's title and body are both empty, as before the events' page first drew them.
     */
    public function announcementEmpty(): bool
    {
        return trim($this->announcement->title) === '' && trim($this->announcement->body) === '';
    }

    /**
     * The choice a set-all button sent, or null where none was pressed.
     *
     * @param  Request  $request  The form.
     */
    public static function allChosen(Request $request): ?string
    {
        $all = FormInput::filled($request, self::ALL);

        return $all === null ? null : self::choice($all);
    }

    /**
     * The choice for one event: Keep where none was sent.
     *
     * @param  string  $eventId  The event's id.
     */
    public function choiceFor(string $eventId): string
    {
        return $this->choices[$eventId] ?? self::KEEP;
    }

    /**
     * The same closure with each of these events set to one choice.
     *
     * @param  list<string>  $eventIds  The events.
     * @param  string  $choice  The choice.
     */
    public function withAll(array $eventIds, string $choice): self
    {
        $choices = $this->choices;
        foreach ($eventIds as $eventId) {
            $choices[$eventId] = $choice;
        }

        return new self($this->startsAt, $this->endsAt, $this->reason, $this->announcement, $choices);
    }

    /**
     * The same closure with only these events' choices, the rest dropped.
     *
     * @param  list<string>  $eventIds  The events of the period.
     */
    public function onlyFor(array $eventIds): self
    {
        return new self($this->startsAt, $this->endsAt, $this->reason, $this->announcement, array_intersect_key($this->choices, array_flip($eventIds)));
    }

    /**
     * A sent choice, read as one of the three.
     *
     * @param  string  $sent  What the form sent.
     */
    private static function choice(string $sent): string
    {
        $action = ClosureEventAction::tryFrom($sent);

        return $action === null ? self::KEEP : $action->value;
    }
}
