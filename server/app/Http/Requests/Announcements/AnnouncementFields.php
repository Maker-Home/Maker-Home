<?php

declare(strict_types=1);

namespace App\Http\Requests\Announcements;

use App\Enums\Announcements\AnnouncementChannel;
use App\Enums\Announcements\AnnouncementWebsiteVisibility;
use App\Enums\Broadcasts\BroadcastChannel;
use App\Http\Requests\Broadcasts\BroadcastFields;
use App\Http\Requests\MailingLists\MailingListFields;
use App\Support\Announcements\AnnouncementText;
use App\Support\Announcements\AnnouncementWriting;
use App\Support\Broadcasts\BroadcastWriting;
use App\Support\Documents\DocumentText;
use App\Support\Documents\PlainDocumentText;
use App\Support\Notifications\TransportDestination;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * What the requests that write an announcement share (docs/design.md MSG-12, EVT-27): how its start and end
 * are written, and its website choice, each read from the request as a typed value; and, under a prefix
 * (`''` for posting one, `'announcement.'` for a closure's), the fields an announcement is posted with, their
 * checks beyond the rules, and the announcement they write. Every session that uses it uses the broadcasts'
 * fields too ({@see BroadcastFields}), whose most destinations it takes.
 */
trait AnnouncementFields
{
    /**
     * The formats a moment is accepted in: ISO 8601 with an offset or `Z`, with no fraction of a second, with
     * milliseconds or with microseconds. Laravel's rule passes a value only when it formats back to the same
     * text, so each form is named: `p` writes `Z` for UTC, where `P` writes `+00:00`.
     */
    private const string MOMENT_FORMATS = 'Y-m-d\TH:i:sP,Y-m-d\TH:i:sp,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.vp,Y-m-d\TH:i:s.uP,Y-m-d\TH:i:s.up';

    /** What a person is told of a start that has passed. */
    private const string START_PASSED = 'The start has passed.';

    /**
     * The rules of a moment.
     *
     * @param  string  $presence  `required` or `sometimes`.
     * @return list<string>
     */
    private static function momentRules(string $presence): array
    {
        return [$presence, 'string', 'date_format:'.self::MOMENT_FORMATS];
    }

    /**
     * The rules of the website choice.
     *
     * @param  string  $presence  `required` or `sometimes`.
     * @return list<mixed>
     */
    private static function visibilityRules(string $presence): array
    {
        return [$presence, Rule::enum(AnnouncementWebsiteVisibility::class)];
    }

    /**
     * A moment as it arrived, where its rules passed; null where they did not, or it was not sent.
     *
     * @param  Validator  $validator  The validator, its rules run.
     * @param  string  $field  The field.
     */
    private function momentSent(Validator $validator, string $field): ?CarbonImmutable
    {
        $value = $this->input($field);

        return is_string($value) && ! $validator->errors()->has($field) ? CarbonImmutable::parse($value)->utc() : null;
    }

    /**
     * Refuse a start that has passed, where it was sent and its rules passed.
     *
     * @param  Validator  $validator  The validator, its rules run.
     * @param  CarbonImmutable  $now  The time now.
     */
    private function refuseStartPassed(Validator $validator, CarbonImmutable $now): void
    {
        $startsAt = $this->momentSent($validator, 'startsAt');
        if ($startsAt !== null && $startsAt->lessThan($now)) {
            $validator->errors()->add('startsAt', self::START_PASSED);
        }
    }

    /**
     * A moment, checked; null where it was left out.
     *
     * @param  string  $field  The field.
     */
    private function moment(string $field): ?CarbonImmutable
    {
        $value = $this->validated($field);

        return is_string($value) ? CarbonImmutable::parse($value)->utc() : null;
    }

    /**
     * The website choice, checked; null where it was left out.
     */
    public function websiteVisibility(): ?AnnouncementWebsiteVisibility
    {
        $visibility = $this->validated('websiteVisibility');

        return is_string($visibility) ? AnnouncementWebsiteVisibility::from($visibility) : null;
    }

    /**
     * The rules of the fields an announcement is posted with, under a prefix: its title, its body, its
     * website choice, the channels it is sent by, and the shared and pinned destinations it goes to. Its start
     * and end are the request's own, and stand after the body.
     *
     * @param  string  $prefix  `''`, or the name of the object the fields are in, ending in a dot.
     * @param  array<string, list<mixed>>  $moments  The rules of the start and the end the request takes, by field, its prefix included.
     * @return array<string, list<mixed>>
     */
    private static function announcementRules(string $prefix, array $moments): array
    {
        return [
            $prefix.'title' => ['required', 'string', 'min:1', 'max:'.AnnouncementText::TITLE_MAX, PlainDocumentText::title()],
            $prefix.'body' => ['required', 'string', 'min:1', 'max:'.AnnouncementText::BODY_MAX, PlainDocumentText::body()],
            ...$moments,
            $prefix.'websiteVisibility' => self::visibilityRules('required'),
            $prefix.'channels' => ['sometimes', 'list', 'max:2'],
            $prefix.'channels.*' => ['distinct', Rule::enum(AnnouncementChannel::class)],
            $prefix.'destinations' => ['sometimes', 'list', 'max:'.self::MOST_DESTINATIONS],
            $prefix.'destinations.*' => ['array'],
            $prefix.'destinations.*.pluginId' => ['required', 'string', MailingListFields::ID_PATTERN],
            $prefix.'destinations.*.destination' => ['required', 'string', 'min:1', 'max:200'],
            $prefix.'pinnedDestinations' => ['sometimes', 'list', 'max:'.self::MOST_DESTINATIONS],
            $prefix.'pinnedDestinations.*' => ['array'],
            $prefix.'pinnedDestinations.*.pluginId' => ['required', 'string', MailingListFields::ID_PATTERN],
            $prefix.'pinnedDestinations.*.destination' => ['required', 'string', 'min:1', 'max:200'],
        ];
    }

    /**
     * The checks the rules cannot state of the fields an announcement is posted with, under a prefix: where
     * a text or a post is ticked, the title and the body together fit in the short version a text and a post
     * carry; and each pinned destination is named once.
     *
     * @param  string  $prefix  `''`, or the name of the object the fields are in, ending in a dot.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    private function announcementChecks(string $prefix): array
    {
        $title = $this->input($prefix.'title');
        $body = $this->input($prefix.'body');
        $channels = $this->input($prefix.'channels');
        $channels = is_array($channels) ? $channels : [];
        $destinations = $this->input($prefix.'destinations');
        $short = in_array(BroadcastChannel::Text->value, $channels, true) || (is_array($destinations) && $destinations !== []);
        $persistent = $this->input($prefix.'pinnedDestinations');
        $persistent = is_array($persistent) ? $persistent : [];

        return [
            $prefix.'body' => static function (Validator $validator) use ($prefix, $title, $body, $short): void {
                if ($short && is_string($title) && is_string($body) && mb_strlen(AnnouncementText::short($title, DocumentText::body($body))) > BroadcastWriting::SHORT_MAX) {
                    $validator->errors()->add($prefix.'body', AnnouncementText::SHORT_TOO_LONG);
                }
            },
            $prefix.'pinnedDestinations' => static function (Validator $validator) use ($prefix, $persistent): void {
                $seen = [];
                foreach ($persistent as $index => $destination) {
                    if (! is_array($destination) || ! is_string($destination['pluginId'] ?? null) || ! is_string($destination['destination'] ?? null)) {
                        continue;
                    }
                    $key = $destination['pluginId'].' '.$destination['destination'];
                    if (isset($seen[$key])) {
                        $validator->errors()->add("{$prefix}pinnedDestinations.{$index}.destination", 'This destination is chosen twice. Choose each destination once.');
                    }
                    $seen[$key] = true;
                }
            },
        ];
    }

    /**
     * The announcement the fields under a prefix write, its body with every line ended by a line feed.
     *
     * @param  string  $prefix  `''`, or the name of the object the fields are in, ending in a dot.
     * @param  ?CarbonImmutable  $startsAt  Its start; null for the moment it is posted.
     * @param  CarbonImmutable  $endsAt  Its end.
     *
     * @throws \LogicException When it is asked for before the input was checked.
     */
    private function announcementWriting(string $prefix, ?CarbonImmutable $startsAt, CarbonImmutable $endsAt): AnnouncementWriting
    {
        $visibility = $this->validated($prefix.'websiteVisibility');
        $channels = $this->validated($prefix.'channels');
        $named = is_array($channels) ? array_map(static fn (mixed $channel): string => (string) $channel, $channels) : [];

        return new AnnouncementWriting(
            (string) $this->validated($prefix.'title'),
            DocumentText::body((string) $this->validated($prefix.'body')),
            $startsAt,
            $endsAt,
            is_string($visibility) ? AnnouncementWebsiteVisibility::from($visibility) : throw new \LogicException('The website choice is read once the input has been checked.'),
            array_values(array_filter(BroadcastChannel::cases(), static fn (BroadcastChannel $channel): bool => in_array($channel->value, $named, true))),
            $this->announcementDestinations($prefix.'destinations'),
            $this->announcementDestinations($prefix.'pinnedDestinations'),
        );
    }

    /**
     * The destinations sent in one field, checked; none where it was left out.
     *
     * @param  string  $field  The field, its prefix included.
     * @return list<TransportDestination>
     *
     * @throws \LogicException When a plugin id passed the rules and is not an id, which the rules prevent.
     */
    private function announcementDestinations(string $field): array
    {
        $destinations = $this->validated($field);
        $read = [];
        foreach (is_array($destinations) ? $destinations : [] as $destination) {
            $destination = (array) $destination;
            $pluginId = PublicId::fromText((string) $destination['pluginId']);
            if ($pluginId instanceof Refusal) {
                throw new \LogicException('A destination\'s plugin id is checked by the rules.');
            }
            $read[] = new TransportDestination($pluginId, (string) $destination['destination']);
        }

        return $read;
    }
}
