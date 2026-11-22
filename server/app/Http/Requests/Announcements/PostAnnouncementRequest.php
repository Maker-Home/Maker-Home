<?php

declare(strict_types=1);

namespace App\Http\Requests\Announcements;

use App\Enums\Blasts\BlastChannel;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Blasts\BlastFields;
use App\Http\Requests\MailingLists\MailingListFields;
use App\Support\Announcements\AnnouncementText;
use App\Support\Announcements\AnnouncementWriting;
use App\Support\Blasts\BlastWriting;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\Documents\DocumentText;
use App\Support\Documents\PlainDocumentText;
use App\Support\Notifications\SharedPlace;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Psr\Clock\ClockInterface;

/**
 * The input of posting an announcement (docs/design.md MSG-12): its title, its body, its start and end, who
 * sees it on the website, and the ticks of where else it goes: email and text to the members in good
 * standing and each shared place a post goes to, at its start, and each persistent place it is kept in from
 * its start to its end. A text and a post carry the title and the body together, so where either is ticked
 * the two must fit in one blast's short version. A persistent place is named once.
 */
#[NamedInput('sharedPlaces.*', 'sharedPlaceInput')]
#[NamedInput('persistentPlaces.*', 'persistentPlaceInput')]
#[Describes('What the announcement says in one line: the subject of its email, and the first line of a text or a post.', field: 'title')]
#[Describes(AnnouncementText::MARKS, field: 'body', checkedBeyondRules: true)]
#[Describes('When it is first shown, and sent where it is ticked: a moment not yet passed. Left out, the moment it is posted. A start that has passed is refused with malformed.', field: 'startsAt', checkedBeyondRules: true)]
#[Describes('When it is no longer shown: a moment after its start and after now, or it is refused with malformed.', field: 'endsAt', checkedBeyondRules: true)]
#[Describes('Who sees it on the website while it is current. The homes of everyone signed in show it whatever this says.', field: 'websiteVisibility')]
#[Describes('The channels it is sent by to the members in good standing, each once: email to every one of them, text to those who agreed to texts. None where it is left out.', field: 'channels')]
#[Describes('The shared places it is posted to, each one its messaging plugin lists now (listSharedPlaces); none where it is left out. A place its plugin does not list, or at no plugin that is on and posts to one, is refused with unknownReference.', field: 'sharedPlaces')]
#[Describes('The message transport that reaches the place.', field: 'sharedPlaces.*.pluginId')]
#[Describes('The transport\'s own name or id for the place.', field: 'sharedPlaces.*.place')]
#[Describes('The persistent places it is kept in from its start to its end, each one its messaging plugin lists now with a persistentMost (listSharedPlaces). Its title and body are added after what the place holds and after any other current announcement there, oldest start first, within the place\'s persistentMost characters in all; one that does not fit waits for room.', field: 'persistentPlaces', checkedBeyondRules: true)]
#[Describes('The messaging plugin that keeps the place.', field: 'persistentPlaces.*.pluginId')]
#[Describes('The plugin\'s own id for the place, as listSharedPlaces gives it. The same place twice is refused with malformed; a place the plugin does not list now with a persistentMost is refused with unknownReference.', field: 'persistentPlaces.*.place')]
#[Example(['title' => 'Wood shop closed Saturday', 'body' => 'The floor is being sealed. It opens again on Sunday.', 'endsAt' => '2030-01-15T12:00:00Z', 'websiteVisibility' => 'everyone', 'channels' => ['email']])]
final class PostAnnouncementRequest extends ApiRequest
{
    use AnnouncementFields;
    use BlastFields;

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
        return [
            'title' => ['required', 'string', 'min:1', 'max:'.AnnouncementText::TITLE_MAX, PlainDocumentText::title()],
            'body' => ['required', 'string', 'min:1', 'max:'.AnnouncementText::BODY_MAX, PlainDocumentText::body()],
            'startsAt' => self::momentRules('sometimes'),
            'endsAt' => self::momentRules('required'),
            'websiteVisibility' => self::visibilityRules('required'),
            'channels' => ['sometimes', 'list', 'max:2'],
            'channels.*' => ['distinct', Rule::enum(BlastChannel::class)->only([BlastChannel::Email, BlastChannel::Text])],
            'sharedPlaces' => ['sometimes', 'list', 'max:'.self::MOST_PLACES],
            'sharedPlaces.*' => ['array'],
            'sharedPlaces.*.pluginId' => ['required', 'string', MailingListFields::ID_PATTERN],
            'sharedPlaces.*.place' => ['required', 'string', 'min:1', 'max:200'],
            'persistentPlaces' => ['sometimes', 'list', 'max:'.self::MOST_PLACES],
            'persistentPlaces.*' => ['array'],
            'persistentPlaces.*.pluginId' => ['required', 'string', MailingListFields::ID_PATTERN],
            'persistentPlaces.*.place' => ['required', 'string', 'min:1', 'max:200'],
        ];
    }

    /**
     * The checks the rules cannot state: a start not yet passed, an end after the start and after now,
     * where a text or a post is ticked, the title and the body together fitting in the short version a text
     * and a post carry, and each persistent place named once.
     *
     * @param  ClockInterface  $clock  The time now.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(ClockInterface $clock): array
    {
        $now = CarbonImmutable::instance($clock->now())->utc();
        $input = $this->all();
        $title = $input['title'] ?? null;
        $body = $input['body'] ?? null;
        $channels = is_array($input['channels'] ?? null) ? $input['channels'] : [];
        $short = in_array(BlastChannel::Text->value, $channels, true) || (is_array($input['sharedPlaces'] ?? null) && $input['sharedPlaces'] !== []);
        $persistent = is_array($input['persistentPlaces'] ?? null) ? $input['persistentPlaces'] : [];

        return [
            'startsAt' => function (Validator $validator) use ($now): void {
                $startsAt = $this->momentSent($validator, 'startsAt');
                if ($startsAt !== null && $startsAt->lessThan($now)) {
                    $validator->errors()->add('startsAt', self::START_PASSED);
                }
            },
            'endsAt' => function (Validator $validator) use ($now): void {
                $endsAt = $this->momentSent($validator, 'endsAt');
                $startsAt = $this->momentSent($validator, 'startsAt') ?? $now;
                if ($endsAt !== null && ($endsAt->lessThanOrEqualTo($startsAt) || $endsAt->lessThanOrEqualTo($now))) {
                    $validator->errors()->add('endsAt', self::END_BEFORE_START);
                }
            },
            'body' => static function (Validator $validator) use ($title, $body, $short): void {
                if ($short && is_string($title) && is_string($body) && mb_strlen(AnnouncementText::short($title, DocumentText::body($body))) > BlastWriting::SHORT_MAX) {
                    $validator->errors()->add('body', AnnouncementText::SHORT_TOO_LONG);
                }
            },
            'persistentPlaces' => static function (Validator $validator) use ($persistent): void {
                $seen = [];
                foreach ($persistent as $index => $place) {
                    if (! is_array($place) || ! is_string($place['pluginId'] ?? null) || ! is_string($place['place'] ?? null)) {
                        continue;
                    }
                    $key = $place['pluginId'].' '.$place['place'];
                    if (isset($seen[$key])) {
                        $validator->errors()->add("persistentPlaces.{$index}.place", 'This place is chosen twice. Choose each place once.');
                    }
                    $seen[$key] = true;
                }
            },
        ];
    }

    /**
     * The announcement asked for, its body with every line ended by a line feed.
     *
     * @throws \LogicException When it is asked for before the input was checked.
     */
    public function writing(): AnnouncementWriting
    {
        return new AnnouncementWriting(
            (string) $this->validated('title'),
            DocumentText::body((string) $this->validated('body')),
            $this->moment('startsAt'),
            $this->moment('endsAt') ?? throw new \LogicException('The end is read once the input has been checked.'),
            $this->websiteVisibility() ?? throw new \LogicException('The website choice is read once the input has been checked.'),
            $this->channelsSent() ?? [],
            $this->placesSent() ?? [],
            $this->persistentPlacesSent(),
        );
    }

    /**
     * The persistent places sent; none where they were left out.
     *
     * @return list<SharedPlace>
     *
     * @throws \LogicException When a plugin id passed the rules and is not an id, which the rules prevent.
     */
    private function persistentPlacesSent(): array
    {
        $places = $this->validated('persistentPlaces');
        $read = [];
        foreach (is_array($places) ? $places : [] as $place) {
            $place = (array) $place;
            $pluginId = PublicId::fromText((string) $place['pluginId']);
            if ($pluginId instanceof Refusal) {
                throw new \LogicException('A persistent place\'s plugin id is checked by the rules.');
            }
            $read[] = new SharedPlace($pluginId, (string) $place['place']);
        }

        return $read;
    }
}
