<?php

declare(strict_types=1);

namespace App\Http\Requests\Closures;

use App\Enums\Closures\ClosureEventAction;
use App\Http\Requests\Announcements\AnnouncementFields;
use App\Http\Requests\Announcements\PostAnnouncementRequest;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Broadcasts\BroadcastFields;
use App\Http\Requests\Events\EventFields;
use App\Http\Requests\MailingLists\MailingListFields;
use App\Support\Announcements\AnnouncementText;
use App\Support\Closures\ClosureEventChoice;
use App\Support\Closures\NewClosure;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Psr\Clock\ClockInterface;

/**
 * The input of declaring a closure (docs/design.md EVT-27): its period, why, its announcement, and for each
 * event of the period the board names, whether it is canceled or its instructors are asked. The
 * announcement is posted with the closure as an announcement is posted, from the declaration until the
 * closure ends: it takes postAnnouncement's fields, but its start and its end, under `announcement`.
 */
#[NamedInput('announcement', 'closureAnnouncementInput')]
#[NamedInput('announcement.destinations.*', 'transportDestinationInput')]
#[NamedInput('announcement.pinnedDestinations.*', 'pinnedDestinationInput')]
#[Describes('When the closure starts.', field: 'startsAt')]
#[Describes('When it ends: after its start, in the future, and at most 366 days after its start. A period that began before now and ends later is taken.', field: 'endsAt', checkedBeyondRules: true)]
#[Describes('Why, as everyone registered for an event it cancels reads it.', field: 'reason')]
#[Describes(self::ANNOUNCEMENT, field: 'announcement')]
#[Describes(PostAnnouncementRequest::TITLE, field: 'announcement.title')]
#[Describes(AnnouncementText::MARKS, field: 'announcement.body', checkedBeyondRules: true)]
#[Describes(PostAnnouncementRequest::WEBSITE_VISIBILITY, field: 'announcement.websiteVisibility')]
#[Describes(PostAnnouncementRequest::CHANNELS, field: 'announcement.channels')]
#[Describes(PostAnnouncementRequest::DESTINATIONS, field: 'announcement.destinations')]
#[Describes(PostAnnouncementRequest::SHARED_PLUGIN, field: 'announcement.destinations.*.pluginId')]
#[Describes(PostAnnouncementRequest::DESTINATION, field: 'announcement.destinations.*.destination')]
#[Describes(PostAnnouncementRequest::PINNED_DESTINATIONS, field: 'announcement.pinnedDestinations', checkedBeyondRules: true)]
#[Describes(PostAnnouncementRequest::PERSISTENT_PLUGIN, field: 'announcement.pinnedDestinations.*.pluginId')]
#[Describes(PostAnnouncementRequest::PINNED_DESTINATION, field: 'announcement.pinnedDestinations.*.destination')]
#[Describes('The events of the period the board names, each once. An event of the period that is not named is kept as it is.', field: 'events', checkedBeyondRules: true)]
#[Describes('A published event, not canceled, with a meeting in the period; any other is refused with unknownReference.', field: 'events.*.eventId')]
#[Describes('Cancel it, as an admin\'s cancel does, or ask its instructors to decide, which needs an instructor on record.', field: 'events.*.action')]
#[Example(['startsAt' => '2030-09-10T00:00:00Z', 'endsAt' => '2030-09-12T00:00:00Z', 'reason' => 'A storm is coming.', 'announcement' => ['title' => 'Closed for the storm', 'body' => 'The space is closed while the storm passes. Stay safe.', 'websiteVisibility' => 'everyone'], 'events' => [['eventId' => 'Ev4tLb9WpY8sHdKq7mZx2N', 'action' => 'cancel']]])]
final class DeclareClosureRequest extends ApiRequest
{
    use AnnouncementFields;
    use BroadcastFields;

    /** The most characters of a reason. */
    public const int REASON_MAX = 500;

    /** What the announcement is. */
    private const string ANNOUNCEMENT = 'The closure\'s announcement, posted with it as postAnnouncement posts one: shown from the declaration until the closure ends, and sent where it is ticked.';

    /** The most events one closure names. */
    public const int MOST_EVENTS = 200;

    /** The most days a closure lasts. */
    public const int MOST_DAYS = 366;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'startsAt' => ['required', 'string', EventFields::MOMENT_FORMATS],
            'endsAt' => ['required', 'string', EventFields::MOMENT_FORMATS],
            'reason' => ['required', 'string', 'min:1', 'max:'.self::REASON_MAX, MailingListFields::LINE_PATTERN],
            'announcement' => ['required', 'array'],
            ...self::announcementRules('announcement.', []),
            'events' => ['present', 'list', 'max:'.self::MOST_EVENTS],
            'events.*' => ['array'],
            'events.*.eventId' => ['required', 'string', EventFields::ID_PATTERN],
            'events.*.action' => ['required', Rule::enum(ClosureEventAction::class)],
        ];
    }

    /**
     * The checks the rules cannot state: the period ends after it starts, ends in the future and lasts at
     * most 366 days, each event is named once, and the announcement's own checks: where a text or a post is
     * ticked, its title and body fit in the short version, and each pinned destination is named once.
     *
     * @param  ClockInterface  $clock  The time now.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(ClockInterface $clock): array
    {
        return [...$this->announcementChecks('announcement.'), 'events' => function (Validator $validator): void {
            $events = $this->input('events');
            $seen = [];
            foreach (is_array($events) ? $events : [] as $index => $event) {
                $eventId = is_array($event) ? ($event['eventId'] ?? null) : null;
                if (! is_string($eventId)) {
                    continue;
                }
                if (isset($seen[$eventId])) {
                    $validator->errors()->add("events.{$index}.eventId", 'Each event is named once.');
                }
                $seen[$eventId] = true;
            }
        }, 'endsAt' => function (Validator $validator) use ($clock): void {
            $startsAt = $this->input('startsAt');
            $endsAt = $this->input('endsAt');
            if ($validator->errors()->has('startsAt') || $validator->errors()->has('endsAt') || ! is_string($startsAt) || ! is_string($endsAt)) {
                return;
            }
            $start = CarbonImmutable::parse($startsAt);
            $end = CarbonImmutable::parse($endsAt);
            if ($end->lessThanOrEqualTo($start)) {
                $validator->errors()->add('endsAt', 'The end time must be after the start time.');
            } elseif ($end->lessThanOrEqualTo($clock->now())) {
                $validator->errors()->add('endsAt', 'The end time must be in the future.');
            } elseif ($end->greaterThan($start->addDays(self::MOST_DAYS))) {
                $validator->errors()->add('endsAt', 'A closure lasts at most '.self::MOST_DAYS.' days.');
            }
        }];
    }

    /**
     * The closure, as sent: its announcement shown from the moment it is posted until the closure ends.
     */
    public function closure(): NewClosure
    {
        $events = [];
        $sent = $this->validated('events');
        foreach (is_array($sent) ? $sent : [] as $event) {
            if (is_array($event)) {
                $events[] = new ClosureEventChoice((string) $event['eventId'], ClosureEventAction::from((string) $event['action']));
            }
        }

        $endsAt = CarbonImmutable::parse((string) $this->validated('endsAt'))->utc();

        return new NewClosure(
            CarbonImmutable::parse((string) $this->validated('startsAt'))->utc()->toDateTimeImmutable(),
            $endsAt->toDateTimeImmutable(),
            (string) $this->validated('reason'),
            $this->announcementWriting('announcement.', null, $endsAt),
            $events,
        );
    }
}
