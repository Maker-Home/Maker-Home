<?php

declare(strict_types=1);

namespace App\Http\Requests\Closures;

use App\Http\Requests\Announcements\AnnouncementFields;
use App\Http\Requests\Announcements\PostAnnouncementRequest;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Broadcasts\BroadcastFields;
use App\Support\Announcements\AnnouncementText;
use App\Support\Announcements\AnnouncementWriting;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;
use Psr\Clock\ClockInterface;

/**
 * The input of lifting a closure (docs/design.md EVT-27): the reopening announcement, posted as an
 * announcement is posted, from now until its end: postAnnouncement's fields, but its start, under
 * `announcement`.
 */
#[NamedInput('announcement', 'reopeningAnnouncementInput')]
#[NamedInput('announcement.destinations.*', 'transportDestinationInput')]
#[NamedInput('announcement.pinnedDestinations.*', 'pinnedDestinationInput')]
#[Describes('The reopening announcement, posted as postAnnouncement posts one: shown from now until its endsAt, and sent where it is ticked.', field: 'announcement')]
#[Describes(PostAnnouncementRequest::TITLE, field: 'announcement.title')]
#[Describes(AnnouncementText::MARKS, field: 'announcement.body', checkedBeyondRules: true)]
#[Describes('When it is no longer shown: a moment after now, or it is refused with invalidArgument.', field: 'announcement.endsAt', checkedBeyondRules: true)]
#[Describes(PostAnnouncementRequest::WEBSITE_VISIBILITY, field: 'announcement.websiteVisibility')]
#[Describes(PostAnnouncementRequest::CHANNELS, field: 'announcement.channels')]
#[Describes(PostAnnouncementRequest::DESTINATIONS, field: 'announcement.destinations')]
#[Describes(PostAnnouncementRequest::SHARED_PLUGIN, field: 'announcement.destinations.*.pluginId')]
#[Describes(PostAnnouncementRequest::DESTINATION, field: 'announcement.destinations.*.destination')]
#[Describes(PostAnnouncementRequest::PINNED_DESTINATIONS, field: 'announcement.pinnedDestinations', checkedBeyondRules: true)]
#[Describes(PostAnnouncementRequest::PERSISTENT_PLUGIN, field: 'announcement.pinnedDestinations.*.pluginId')]
#[Describes(PostAnnouncementRequest::PINNED_DESTINATION, field: 'announcement.pinnedDestinations.*.destination')]
#[Example(['announcement' => ['title' => 'Open again', 'body' => 'The storm has passed and the space is open again.', 'endsAt' => '2030-09-19T00:00:00Z', 'websiteVisibility' => 'everyone', 'channels' => ['email']]])]
final class LiftClosureRequest extends ApiRequest
{
    use AnnouncementFields;
    use BroadcastFields;

    /** What a person is told of an end that is not after now. */
    private const string END_PASSED = 'The end must be in the future.';

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'announcement' => ['required', 'array'],
            ...self::announcementRules('announcement.', ['announcement.endsAt' => self::momentRules('required')]),
        ];
    }

    /**
     * The checks the rules cannot state: an end after now, and the announcement's own checks: where a text
     * or a post is ticked, its title and body fit in the short version, and each pinned destination is named
     * once.
     *
     * @param  ClockInterface  $clock  The time now.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(ClockInterface $clock): array
    {
        $now = CarbonImmutable::instance($clock->now())->utc();

        return [
            'announcement.endsAt' => function (Validator $validator) use ($now): void {
                $endsAt = $this->momentSent($validator, 'announcement.endsAt');
                if ($endsAt !== null && $endsAt->lessThanOrEqualTo($now)) {
                    $validator->errors()->add('announcement.endsAt', self::END_PASSED);
                }
            },
            ...$this->announcementChecks('announcement.'),
        ];
    }

    /**
     * The reopening announcement, shown from the moment it is posted until its end.
     *
     * @throws \LogicException When it is asked for before the input was checked.
     */
    public function reopening(): AnnouncementWriting
    {
        return $this->announcementWriting('announcement.', null, $this->moment('announcement.endsAt') ?? throw new \LogicException('The end is read once the input has been checked.'));
    }
}
