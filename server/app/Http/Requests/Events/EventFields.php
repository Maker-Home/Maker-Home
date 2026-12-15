<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\WaitlistMode;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Courses\WhoCanComeFields;
use App\Http\Requests\Items\ListedItemFields;
use App\Services\Events\EventRepository;
use App\Support\Documents\DocumentText;
use App\Support\Documents\PlainDocumentText;
use App\Support\EventListings\ListingChoice;
use App\Support\Events\BookedAreaInput;
use App\Support\Events\EventInput;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventSchedule;
use App\Support\Events\EventTimesInput;
use App\Support\Events\GuestRule;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The rules the events part's form requests share (docs/design.md EVT-1, EVT-5, EVT-12, EVT-15, EVT-28,
 * EVT-29): an event's facts, its place and its times, each as the API names it.
 */
final class EventFields
{
    /** What a public id is. */
    public const string ID_PATTERN = 'regex:/^[A-Za-z0-9]{22,64}$/';

    /** An ISO 4217 code. */
    public const string CURRENCY_PATTERN = 'regex:/^[A-Z]{3}$/';

    /** A day. */
    public const string DAY_FORMAT = 'date_format:Y-m-d';

    /** A moment in ISO 8601, with an offset or `Z`, to the second, the millisecond or the microsecond. */
    public const string MOMENT_FORMATS = 'date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:sp,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.vp,Y-m-d\TH:i:s.uP,Y-m-d\TH:i:s.up';

    /** The most characters of a description. */
    public const int DESCRIPTION_MAX = 20000;

    /** The most characters of a note. */
    public const int NOTE_MAX = 2000;

    /** The most characters of a reason. */
    public const int REASON_MAX = 500;

    /** What the field of the areas an event books says (EVT-25). */
    public const string AREAS_WORDS = 'The areas it books, in order, one or more for an event in areas and none for another place; the first is the event\'s place on the calendar. Each is held for its part, or for the whole event, and one at a time an area is held by another event is refused with areaClash, unless allowDoubleBooking is true. Parts may overlap and need not fill the event, and an area may be named twice.';

    /** What the field of an area an event books says. */
    public const string AREA_ID_WORDS = 'The area, not retired or one this event books already.';

    /** What the start of an area's part says. */
    public const string AREA_STARTS_WORDS = 'The start of the part of the event the area is held for, inside the event, sent with endsAt. Both left out, it is held for the whole event.';

    /** What the end of an area's part says. */
    public const string AREA_ENDS_WORDS = 'The end of the part, after its start and inside the event, sent with startsAt.';

    /** What the field that saves a double booking says. */
    public const string DOUBLE_BOOKING_WORDS = 'True to save it although it is at a time another event holds an area it names: the double booking stands. Left out or false, that is answered with areaClash and nothing is saved.';

    /** What sending an early check-in or Start class anyway does (EVT-9, INS-2). */
    public const string EARLY_WORDS = 'True to take it although the event starts later than the organization\'s minutes from now. Left out or false, that is answered with tooEarly, which gives the event\'s start, and nothing is taken. Where the organization refuses an early one outright, it is refused whatever this says.';

    /** The most places one event names a choice for. */
    public const int MOST_LISTING_CHOICES = 50;

    /** What the field of the places an event is posted to says (EVT-13, EVT-38). */
    public const string LISTING_CHOICES_WORDS = 'Where it is posted when it is published: a choice for each place listEventPublishers lists, each place at most once, sent whole. A place left out follows its default for the type of event. Once the event is published its places are fixed: a place switched off is canceled there, and one switched back on is posted afresh. A place that is no option of the event is refused with unknownReference, and a repeat, which is posted with the first event of its run, is refused with invalidArgument.';

    /** The most seats of one event. */
    private const int MOST_SEATS = 10000;

    /**
     * The rules of an event's facts.
     *
     * Every fact may be left out: a general event that is made with no title is refused by the events part,
     * and a class is sent none of its course's facts.
     *
     * @return array<string, list<mixed>>
     */
    public static function detailRules(): array
    {
        $rules = [
            'title' => ['sometimes', 'string', 'min:1', 'max:'.DocumentText::TITLE_MAX, PlainDocumentText::title()],
            'description' => ['sometimes', 'string', 'max:'.self::DESCRIPTION_MAX, PlainDocumentText::body()],
            'categoryIds' => ['sometimes', 'list', 'min:1', 'max:'.EventRepository::MOST_CATEGORIES],
            'categoryIds.*' => ['string', self::ID_PATTERN, 'distinct'],
            'courseId' => ['sometimes', 'nullable', 'string', self::ID_PATTERN],
            'private' => ['sometimes', 'boolean:strict'],
            'note' => ['sometimes', 'nullable', 'string', 'max:'.self::NOTE_MAX, PlainDocumentText::body()],
            'registration' => ['sometimes', Rule::enum(EventRegistration::class)],
            'seats' => ['sometimes', 'nullable', 'integer:strict', 'min:1', 'max:'.self::MOST_SEATS],
            ...PricingLevelFields::rules(),
            ...AgreementsAskedFields::rules(),
            ...PricingLevelChangeFields::rules(),
            ...KeepsMaterialsFeeFields::rules(),
            ...WhoCanComeFields::rules(false),
            ...EventTermsFields::rules(),
            'guestLimit' => ['sometimes', 'integer:strict', 'min:0', 'max:'.GuestRule::MOST],
            'waitlistMode' => ['sometimes', 'nullable', Rule::enum(WaitlistMode::class)],
        ];

        return $rules;
    }

    /**
     * The rules of a place.
     *
     * @param  bool  $required  Whether it must be sent.
     * @return array<string, list<mixed>>
     */
    public static function placeRules(bool $required): array
    {
        return [
            'place' => [$required ? 'required' : 'sometimes', 'array', 'min:1'],
            'place.type' => [$required ? 'required' : 'required_with:place', Rule::enum(EventPlaceType::class)],
            'place.onlineLink' => ['sometimes', 'string', 'url', 'max:2000'],
            'place.words' => ['sometimes', 'string', 'min:1', 'max:'.DocumentText::TITLE_MAX, PlainDocumentText::title()],
        ];
    }

    /**
     * The rules of an event's times: its start, its end and the areas it books.
     *
     * @param  bool  $startRequired  Whether its start must be sent, as a new event's.
     * @return array<string, list<mixed>>
     */
    public static function timesRules(bool $startRequired): array
    {
        return [
            'startsAt' => [$startRequired ? 'required' : 'sometimes', 'string', self::MOMENT_FORMATS],
            'endsAt' => ['sometimes', 'string', self::MOMENT_FORMATS],
            ...self::areaRules('areas'),
        ];
    }

    /**
     * The rules of the areas an event books (EVT-25): each area's id, and the part of the event it is held
     * for, its start and its end, both or neither.
     *
     * @param  string  $field  The field of the list, such as `areas`.
     * @return array<string, list<mixed>>
     */
    public static function areaRules(string $field): array
    {
        return [
            $field => ['sometimes', 'list'],
            "{$field}.*" => ['array'],
            "{$field}.*.areaId" => ['required', 'string', self::ID_PATTERN],
            "{$field}.*.startsAt" => ['sometimes', 'string', self::MOMENT_FORMATS],
            "{$field}.*.endsAt" => ['sometimes', 'string', self::MOMENT_FORMATS],
        ];
    }

    /**
     * The areas an event books as sent, in the order sent.
     *
     * @param  ?array<mixed>  $areas  The list as validated, each area an array of its fields; null for none sent.
     * @return list<BookedAreaInput>
     */
    public static function areas(?array $areas): array
    {
        if ($areas === null) {
            return [];
        }
        $named = [];
        foreach ($areas as $area) {
            $area = (array) $area;
            $named[] = new BookedAreaInput((string) $area['areaId'], is_string($area['startsAt'] ?? null) ? self::moment($area['startsAt']) : null, is_string($area['endsAt'] ?? null) ? self::moment($area['endsAt']) : null);
        }

        return $named;
    }

    /**
     * The rules of where an event is posted (EVT-13, EVT-38).
     *
     * @return array<string, list<mixed>>
     */
    public static function listingChoiceRules(): array
    {
        return [
            'listingChoices' => ['sometimes', 'list', 'max:'.self::MOST_LISTING_CHOICES],
            'listingChoices.*' => ['array'],
            'listingChoices.*.publisherId' => ['required', 'string', self::ID_PATTERN],
            'listingChoices.*.posted' => ['required', 'boolean:strict'],
        ];
    }

    /**
     * Where the event is posted, as validated; null where it was not sent.
     *
     * @param  ApiRequest  $request  The request, validated.
     * @return ?list<ListingChoice>
     */
    public static function listingChoices(ApiRequest $request): ?array
    {
        $sent = $request->validated('listingChoices');
        if (! is_array($sent)) {
            return null;
        }
        $choices = [];
        foreach ($sent as $choice) {
            $choice = (array) $choice;
            $choices[] = new ListingChoice((string) $choice['publisherId'], $choice['posted'] === true);
        }

        return $choices;
    }

    /**
     * The rule of the field that saves a double booking (EVT-25).
     *
     * @return array<string, list<mixed>>
     */
    public static function doubleBookingRules(): array
    {
        return ['allowDoubleBooking' => ['sometimes', 'boolean:strict']];
    }

    /**
     * The rule of the field that takes an early check-in or Start class (EVT-9, INS-2).
     *
     * @return array<string, list<mixed>>
     */
    public static function earlyRules(): array
    {
        return ['allowEarly' => ['sometimes', 'boolean:strict']];
    }

    /**
     * Whether the caller said to take an early check-in or Start class: false where the field was left out.
     *
     * @param  ApiRequest  $request  The request, validated.
     */
    public static function allowEarly(ApiRequest $request): bool
    {
        return $request->validated('allowEarly', false) === true;
    }

    /**
     * Whether the caller said to save a double booking: false where the field was left out.
     *
     * @param  ApiRequest  $request  The request, validated.
     */
    public static function allowDoubleBooking(ApiRequest $request): bool
    {
        return $request->validated('allowDoubleBooking', false) === true;
    }

    /**
     * The checks the rules cannot state: a place names exactly the fact its type takes, an age band is given
     * one line, a place an event is posted to is named once, an event sent with its end ends after it
     * starts, and hours are not sent with a change of pricing level not allowed.
     *
     * @param  ApiRequest  $request  The request, its input as sent.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public static function after(ApiRequest $request): array
    {
        $checks = [];
        if (array_key_exists('place', $request->rules())) {
            $checks['place'] = static function (Validator $validator) use ($request): void {
                $place = $request->input('place');
                if (! is_array($place) || ! is_string($place['type'] ?? null)) {
                    return;
                }
                $type = EventPlaceType::tryFrom($place['type']);
                $wanted = match ($type) {
                    EventPlaceType::Area => [],
                    EventPlaceType::Online => ['onlineLink'],
                    EventPlaceType::Elsewhere => ['words'],
                    null => null,
                };
                $given = array_values(array_intersect(['onlineLink', 'words'], array_keys($place)));
                if ($wanted !== null && $given !== $wanted) {
                    $validator->errors()->add('place', $wanted === [] ? 'A place in areas is sent with its type alone: its areas are sent beside it.' : "A place of this type is sent with {$wanted[0]} and nothing else.");
                }
            };
        }
        if (array_key_exists(WhoCanComeFields::FIELD, $request->rules())) {
            $checks[WhoCanComeFields::FIELD.'.ageLines'] = WhoCanComeFields::after($request);
        }
        if (array_key_exists(PricingLevelChangeFields::FIELD, $request->rules())) {
            $checks[PricingLevelChangeFields::FIELD] = PricingLevelChangeFields::after($request);
        }
        if (array_key_exists('listingChoices', $request->rules())) {
            $checks['listingChoices'] = static function (Validator $validator) use ($request): void {
                $choices = $request->input('listingChoices');
                if (! is_array($choices)) {
                    return;
                }
                $ids = array_map(static fn (mixed $choice): mixed => is_array($choice) ? ($choice['publisherId'] ?? null) : null, $choices);
                $named = array_filter($ids, is_string(...));
                if (count($named) !== count(array_unique($named))) {
                    $validator->errors()->add('listingChoices', 'Each place is named once.');
                }
            };
        }
        if (array_key_exists('endsAt', $request->rules())) {
            $checks['endsAt'] = static function (Validator $validator) use ($request): void {
                $start = $request->input('startsAt');
                $end = $request->input('endsAt');
                if (is_string($start) && is_string($end) && ! $validator->errors()->has('startsAt') && ! $validator->errors()->has('endsAt')
                    && CarbonImmutable::parse($end)->lessThanOrEqualTo(CarbonImmutable::parse($start))) {
                    $validator->errors()->add('endsAt', 'An event ends after it starts.');
                }
            };
        }

        return $checks;
    }

    /**
     * The facts sent, as validated.
     *
     * @param  ApiRequest  $request  The request, validated.
     */
    public static function input(ApiRequest $request): EventInput
    {
        /** @var array<string, mixed> $body */
        $body = $request->validated();
        $sent = array_values(array_intersect(EventInput::FIELDS, array_keys($body)));
        $note = $body['note'] ?? null;
        $categoryIds = is_array($body['categoryIds'] ?? null) ? array_values(array_map('strval', $body['categoryIds'])) : null;
        $terms = EventTermsFields::of($body);

        return new EventInput(
            sent: $sent,
            title: is_string($body['title'] ?? null) ? $body['title'] : null,
            description: is_string($body['description'] ?? null) ? DocumentText::body($body['description']) : null,
            categoryIds: $categoryIds,
            courseId: is_string($body['courseId'] ?? null) ? $body['courseId'] : null,
            audience: WhoCanComeFields::audience($request),
            registration: is_string($body['registration'] ?? null) ? EventRegistration::from($body['registration']) : null,
            seats: is_int($body['seats'] ?? null) ? $body['seats'] : null,
            pricingLevels: is_array($body[PricingLevelFields::FIELD] ?? null) ? PricingLevelFields::levels($body[PricingLevelFields::FIELD]) : null,
            agreementsAsked: AgreementsAskedFields::of($body),
            ageLines: WhoCanComeFields::ageLines($request),
            cancelHoursBefore: $terms->cancelHoursBefore,
            cancellationFeePercent: $terms->cancellationFeePercent,
            registrationClosesHoursBefore: $terms->registrationClosesHoursBefore,
            private: is_bool($body['private'] ?? null) ? $body['private'] : null,
            note: is_string($note) ? DocumentText::body($note) : null,
            guestLimit: is_int($body['guestLimit'] ?? null) ? $body['guestLimit'] : null,
            waitlistMode: is_string($body['waitlistMode'] ?? null) ? WaitlistMode::from($body['waitlistMode']) : null,
            pricingLevelChangeHoursBefore: PricingLevelChangeFields::of($body),
            pricingLevelChangeAllowed: PricingLevelChangeFields::allowed($body),
            keepsMaterialsFee: KeepsMaterialsFeeFields::of($body),
            itemIds: ListedItemFields::of($body),
        );
    }

    /**
     * The place sent, as validated; null where none was sent.
     *
     * @param  ApiRequest  $request  The request, validated.
     */
    public static function place(ApiRequest $request): ?EventPlaceInput
    {
        $place = $request->validated('place');
        if (! is_array($place)) {
            return null;
        }
        $text = static fn (string $name): ?string => is_string($place[$name] ?? null) ? $place[$name] : null;

        return new EventPlaceInput(EventPlaceType::from((string) $place['type']), $text('onlineLink'), $text('words'));
    }

    /**
     * The times sent, as validated, for a new event: its start, its end where sent, and its areas.
     *
     * @param  ApiRequest  $request  The request, validated.
     *
     * @throws \LogicException When it is read before the input was checked, or of a request whose start is not required.
     */
    public static function times(ApiRequest $request): EventTimesInput
    {
        $start = $request->validated('startsAt');
        if (! is_string($start)) {
            throw new \LogicException('A new event\'s start is read once the input has been checked.');
        }
        $end = $request->validated('endsAt');
        $areas = $request->validated('areas');

        return new EventTimesInput(self::moment($start), is_string($end) ? self::moment($end) : null, self::areas(is_array($areas) ? $areas : null));
    }

    /**
     * The times and place sent, as validated, each null where it was not sent, with the reason.
     *
     * @param  ApiRequest  $request  The request, validated.
     */
    public static function schedule(ApiRequest $request): EventSchedule
    {
        $start = $request->validated('startsAt');
        $end = $request->validated('endsAt');
        $areas = $request->validated('areas');
        $reason = $request->validated('reason');

        return new EventSchedule(
            is_string($start) ? self::moment($start) : null,
            is_string($end) ? self::moment($end) : null,
            is_array($areas) ? self::areas($areas) : null,
            self::place($request),
            is_string($reason) ? $reason : null,
        );
    }

    /**
     * A moment as sent, in UTC.
     *
     * @param  string  $value  The moment's text as validated.
     */
    private static function moment(string $value): \DateTimeImmutable
    {
        return CarbonImmutable::parse($value)->utc()->toDateTimeImmutable();
    }
}
