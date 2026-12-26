<?php

declare(strict_types=1);

namespace App\Http\Requests\Announcements;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Broadcasts\BroadcastFields;
use App\Support\Announcements\AnnouncementChange;
use App\Support\Announcements\AnnouncementText;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;
use App\Support\Documents\DocumentText;
use App\Support\Documents\PlainDocumentText;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;
use Psr\Clock\ClockInterface;

/**
 * The input of changing an announcement (MSG-12): its title, its body, its website choice,
 * its end and, while it is scheduled, its start. Where it is sent was fixed at posting, so nothing else is
 * taken. While its broadcast's send has not started, a new title, body or start is carried
 * into that broadcast, which is ordered again at the start; what was sent stays sent.
 */
#[Example(['title' => 'Shop closes early on Friday', 'body' => 'The shop closes early on Friday for a safety walk-through. Open again Saturday at 9 AM.', 'endsAt' => '2030-05-04T04:00:00Z'])]
#[MinimumFields(1)]
#[Describes('Only the fields sent are changed. While the announcement\'s broadcast has not started, a new title, body or start is carried into the broadcast, which is sent at the start, or now where the start has come; what was sent by email, by text or to a destination stays as it was sent. An announcement that has ended is refused with announcementEnded.')]
#[Describes('What the announcement says in one line.', field: 'title')]
#[Describes(AnnouncementText::MARKS.' Where it is still to be sent by text or to a destination, the title and the body together must fit in a text, or it is refused with invalidArgument.', field: 'body')]
#[Describes('Who sees it on the website while it is current.', field: 'websiteVisibility')]
#[Describes('When it is first shown and sent: taken only while it is scheduled and its broadcast has not started, and refused with invalidArgument otherwise, or where it has passed or does not come before the end.', field: 'startsAt', checkedBeyondRules: true)]
#[Describes('When it is no longer shown: a moment after its start and after now, or it is refused with invalidArgument.', field: 'endsAt')]
final class ChangeAnnouncementRequest extends ApiRequest
{
    use AnnouncementFields;
    use BroadcastFields;

    /**
     * The fields, each optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'string', 'min:1', 'max:'.AnnouncementText::TITLE_MAX, PlainDocumentText::title()],
            'body' => ['sometimes', 'string', 'min:1', 'max:'.AnnouncementText::BODY_MAX, PlainDocumentText::body()],
            'websiteVisibility' => self::visibilityRules('sometimes'),
            'startsAt' => self::momentRules('sometimes'),
            'endsAt' => self::momentRules('sometimes'),
        ];
    }

    /**
     * The check the rules cannot state and the announcement is not needed for: a start that has not passed.
     * Whether the start may change at all, and an end after the start, are the change's own, since they
     * read the announcement as it stands.
     *
     * @param  ClockInterface  $clock  The time now.
     * @return array<string, \Closure(Validator): void> The check by the field it can fail.
     */
    public function after(ClockInterface $clock): array
    {
        return [
            'startsAt' => function (Validator $validator) use ($clock): void {
                $this->refuseStartPassed($validator, CarbonImmutable::instance($clock->now()));
            },
        ];
    }

    /**
     * The change asked for, the body with every line ended by a line feed.
     */
    public function change(): AnnouncementChange
    {
        $title = $this->validated('title');
        $body = $this->validated('body');

        return new AnnouncementChange(
            is_string($title) ? $title : null,
            is_string($body) ? DocumentText::body($body) : null,
            $this->websiteVisibility(),
            $this->moment('startsAt'),
            $this->moment('endsAt'),
        );
    }
}
