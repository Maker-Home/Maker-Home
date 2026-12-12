<?php

declare(strict_types=1);

namespace App\Http\Requests\Announcements;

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
 * The input of posting an announcement (docs/design.md MSG-12): its title, its body, its start and end, who
 * sees it on the website, and the ticks of where else it goes: email and text to the members in good
 * standing and each destination a post goes to, at its start, and each pinned destination it is kept in from
 * its start to its end. A text and a post carry the title and the body together, so where either is ticked
 * the two must fit in one broadcast's short version. A pinned destination is named once.
 */
#[NamedInput('destinations.*', 'transportDestinationInput')]
#[NamedInput('pinnedDestinations.*', 'pinnedDestinationInput')]
#[Describes(self::TITLE, field: 'title')]
#[Describes(AnnouncementText::MARKS, field: 'body', checkedBeyondRules: true)]
#[Describes('When it is first shown, and sent where it is ticked: a moment not yet passed. Left out, the moment it is posted. A start that has passed is refused with invalidArgument.', field: 'startsAt', checkedBeyondRules: true)]
#[Describes('When it is no longer shown: a moment after its start and after now, or it is refused with invalidArgument.', field: 'endsAt', checkedBeyondRules: true)]
#[Describes(self::WEBSITE_VISIBILITY, field: 'websiteVisibility')]
#[Describes(self::CHANNELS, field: 'channels')]
#[Describes(self::DESTINATIONS, field: 'destinations')]
#[Describes(self::SHARED_PLUGIN, field: 'destinations.*.pluginId')]
#[Describes(self::DESTINATION, field: 'destinations.*.destination')]
#[Describes(self::PINNED_DESTINATIONS, field: 'pinnedDestinations', checkedBeyondRules: true)]
#[Describes(self::PERSISTENT_PLUGIN, field: 'pinnedDestinations.*.pluginId')]
#[Describes(self::PINNED_DESTINATION, field: 'pinnedDestinations.*.destination')]
#[Example(['title' => 'Wood shop closed Saturday', 'body' => 'The floor is being sealed. It opens again on Sunday.', 'endsAt' => '2030-01-15T12:00:00Z', 'websiteVisibility' => 'everyone', 'channels' => ['email']])]
final class PostAnnouncementRequest extends ApiRequest
{
    use AnnouncementFields;
    use BroadcastFields;

    /** What an announcement's title is. */
    public const string TITLE = 'What the announcement says in one line: the subject of its email, and the first line of a text or a post.';

    /** What an announcement's website choice is. */
    public const string WEBSITE_VISIBILITY = 'Who sees it on the website while it is current. The homes of everyone signed in show it whatever this says.';

    /** What an announcement's channels are. */
    public const string CHANNELS = 'The channels it is sent by to the members in good standing, each once: email to every one of them, text to those who agreed to texts. None where it is left out.';

    /** What an announcement's destinations are. */
    public const string DESTINATIONS = 'The destinations it is posted to, each one its messaging plugin lists now (listDestinations); none where it is left out. A destination its plugin does not list, or at no plugin that is on and posts to one, is refused with unknownReference.';

    /** What a destination's plugin is. */
    public const string SHARED_PLUGIN = 'The message transport that reaches the destination.';

    /** What a destination is. */
    public const string DESTINATION = 'The transport\'s own name or id for the destination.';

    /** What an announcement's pinned destinations are. */
    public const string PINNED_DESTINATIONS = 'The pinned destinations it is kept in from its start to its end, each one its messaging plugin lists now with a pinMaxLength (listDestinations). Its title and body are added after what the destination holds and after any other current announcement there, oldest start first, within the destination\'s pinMaxLength characters in all; one that does not fit waits for room.';

    /** What a pinned destination's plugin is. */
    public const string PERSISTENT_PLUGIN = 'The messaging plugin that keeps the destination.';

    /** What a pinned destination is. */
    public const string PINNED_DESTINATION = 'The plugin\'s own id for the destination, as listDestinations gives it. The same destination twice is refused with invalidArgument; a destination the plugin does not list now with a pinMaxLength is refused with unknownReference.';

    /** What a person is told of an end that does not come after the start. */
    private const string END_BEFORE_START = 'The end must come after the start.';

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return self::announcementRules('', [
            'startsAt' => self::momentRules('sometimes'),
            'endsAt' => self::momentRules('required'),
        ]);
    }

    /**
     * The checks the rules cannot state: a start not yet passed, an end after the start and after now,
     * where a text or a post is ticked, the title and the body together fitting in the short version a text
     * and a post carry, and each pinned destination named once.
     *
     * @param  ClockInterface  $clock  The time now.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(ClockInterface $clock): array
    {
        $now = CarbonImmutable::instance($clock->now())->utc();

        return [
            'startsAt' => function (Validator $validator) use ($now): void {
                $this->refuseStartPassed($validator, $now);
            },
            'endsAt' => function (Validator $validator) use ($now): void {
                $endsAt = $this->momentSent($validator, 'endsAt');
                $startsAt = $this->momentSent($validator, 'startsAt') ?? $now;
                if ($endsAt !== null && ($endsAt->lessThanOrEqualTo($startsAt) || $endsAt->lessThanOrEqualTo($now))) {
                    $validator->errors()->add('endsAt', self::END_BEFORE_START);
                }
            },
            ...$this->announcementChecks(''),
        ];
    }

    /**
     * The announcement asked for, its body with every line ended by a line feed.
     *
     * @throws \LogicException When it is asked for before the input was checked.
     */
    public function writing(): AnnouncementWriting
    {
        return $this->announcementWriting('', $this->moment('startsAt'), $this->moment('endsAt') ?? throw new \LogicException('The end is read once the input has been checked.'));
    }
}
