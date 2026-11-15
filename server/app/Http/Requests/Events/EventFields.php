<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Enums\EventGround\AgeLine;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceKind;
use App\Enums\Events\EventRegistration;
use App\Http\Requests\ApiRequest;
use App\Services\Events\EventBook;
use App\Support\Events\EventInput;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\MeetingInput;
use App\Support\Memberships\Money;
use App\Support\Pages\PageText;
use App\Support\Pages\PlainPageText;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The rules the events part's form requests share (docs/design.md EVT-1, EVT-5, EVT-12, EVT-15, EVT-28,
 * EVT-29): an event's facts, its place and its meetings, each as the API names it.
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

    /** The most characters of a reason. */
    public const int REASON_MAX = 500;

    /** The most meetings of one event. */
    public const int MOST_MEETINGS = 60;

    /** The most seats of one event. */
    private const int MOST_SEATS = 10000;

    /** The most hours before an event that the full refund may end: a year. */
    private const int MOST_CANCEL_HOURS = 8760;

    /** The most minor units of one price. */
    private const int MOST_MINOR_UNITS = 100000000;

    /**
     * The rules of an event's facts.
     *
     * @param  bool  $creating  Whether an event is made, which must be sent its title; otherwise every
     *                          fact may be left out.
     * @return array<string, list<mixed>>
     */
    public static function factRules(bool $creating): array
    {
        $rules = [
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'min:1', 'max:'.PageText::TITLE_MAX, PlainPageText::title()],
            'description' => ['sometimes', 'string', 'max:'.self::DESCRIPTION_MAX, PlainPageText::body()],
            'categoryIds' => ['sometimes', 'list', 'min:1', 'max:'.EventBook::MOST_CATEGORIES],
            'categoryIds.*' => ['string', self::ID_PATTERN, 'distinct'],
            'courseId' => ['sometimes', 'nullable', 'string', self::ID_PATTERN],
            'audience' => ['sometimes', Rule::enum(EventAudience::class)],
            'registration' => ['sometimes', Rule::enum(EventRegistration::class)],
            'seats' => ['sometimes', 'nullable', 'integer:strict', 'min:1', 'max:'.self::MOST_SEATS],
            'prices' => ['sometimes', 'array', 'min:1'],
            'waiverAsked' => ['sometimes', 'boolean:strict'],
            'ageLines' => ['sometimes', 'list', 'max:20'],
            'ageLines.*' => ['array'],
            'ageLines.*.fromAge' => ['required', 'integer:strict', 'min:0', 'max:150'],
            'ageLines.*.line' => ['required', Rule::enum(AgeLine::class)],
            'cancelHoursBefore' => ['sometimes', 'integer:strict', 'min:0', 'max:'.self::MOST_CANCEL_HOURS],
            'refundPercentAfter' => ['sometimes', 'integer:strict', 'min:0', 'max:100'],
            'registrationClosesAt' => ['sometimes', 'nullable', 'string', self::MOMENT_FORMATS],
        ];
        foreach (['member', 'nonmember', 'materialsFee'] as $price) {
            $rules["prices.{$price}"] = ['sometimes', 'nullable', 'array', 'min:1'];
            $rules["prices.{$price}.amount"] = ["required_with:prices.{$price}", 'integer:strict', 'min:0', 'max:'.self::MOST_MINOR_UNITS];
            $rules["prices.{$price}.currency"] = ["required_with:prices.{$price}", 'string', self::CURRENCY_PATTERN];
        }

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
            'place.kind' => [$required ? 'required' : 'required_with:place', Rule::enum(EventPlaceKind::class)],
            'place.roomId' => ['sometimes', 'string', self::ID_PATTERN],
            'place.onlineLink' => ['sometimes', 'string', 'url', 'max:2000'],
            'place.words' => ['sometimes', 'string', 'min:1', 'max:'.PageText::TITLE_MAX, PlainPageText::title()],
        ];
    }

    /**
     * The rules of the meetings.
     *
     * @param  bool  $required  Whether they must be sent, and may each name a meeting the event has.
     * @return array<string, list<mixed>>
     */
    public static function meetingRules(bool $required): array
    {
        $rules = [
            'meetings' => [$required ? 'required' : 'sometimes', 'list', 'min:1', 'max:'.self::MOST_MEETINGS],
            'meetings.*' => ['array'],
            'meetings.*.startsAt' => ['required', 'string', self::MOMENT_FORMATS],
            'meetings.*.endsAt' => ['sometimes', 'string', self::MOMENT_FORMATS],
        ];
        if ($required) {
            $rules['meetings.*.id'] = ['sometimes', 'string', self::ID_PATTERN];
        }

        return $rules;
    }

    /**
     * The checks the rules cannot state: a place names exactly the fact its kind takes, an age band is named
     * once, and a meeting sent with its end ends after it starts.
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
                if (! is_array($place) || ! is_string($place['kind'] ?? null)) {
                    return;
                }
                $kind = EventPlaceKind::tryFrom($place['kind']);
                $wanted = match ($kind) {
                    EventPlaceKind::Room => 'roomId',
                    EventPlaceKind::Online => 'onlineLink',
                    EventPlaceKind::Elsewhere => 'words',
                    null => null,
                };
                $given = array_values(array_intersect(['roomId', 'onlineLink', 'words'], array_keys($place)));
                if ($wanted !== null && $given !== [$wanted]) {
                    $validator->errors()->add('place', "A place of this kind is sent with {$wanted} and nothing else.");
                }
            };
        }
        if (array_key_exists('ageLines', $request->rules())) {
            $checks['ageLines'] = static function (Validator $validator) use ($request): void {
                $lines = $request->input('ageLines');
                if (! is_array($lines)) {
                    return;
                }
                $ages = array_map(static fn (mixed $line): mixed => is_array($line) ? ($line['fromAge'] ?? null) : null, $lines);
                if (count($ages) !== count(array_unique($ages, SORT_REGULAR))) {
                    $validator->errors()->add('ageLines', 'Each age band is named once.');
                }
            };
        }
        if (array_key_exists('meetings', $request->rules())) {
            $checks['meetings'] = static function (Validator $validator) use ($request): void {
                $meetings = $request->input('meetings');
                if (! is_array($meetings) || $validator->errors()->has('meetings.*')) {
                    return;
                }
                foreach ($meetings as $meeting) {
                    if (is_array($meeting) && is_string($meeting['startsAt'] ?? null) && is_string($meeting['endsAt'] ?? null)
                        && CarbonImmutable::parse($meeting['endsAt'])->lessThanOrEqualTo(CarbonImmutable::parse($meeting['startsAt']))) {
                        $validator->errors()->add('meetings', 'A meeting ends after it starts.');

                        return;
                    }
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
        $prices = is_array($body['prices'] ?? null) ? $body['prices'] : [];
        foreach (['member', 'nonmember', 'materialsFee'] as $price) {
            if (array_key_exists($price, $prices)) {
                $sent[] = 'prices.'.$price;
            }
        }
        $lines = null;
        if (is_array($body['ageLines'] ?? null)) {
            $lines = [];
            foreach ($body['ageLines'] as $line) {
                $line = (array) $line;
                $lines[] = ['fromAge' => (int) $line['fromAge'], 'line' => AgeLine::from((string) $line['line'])];
            }
        }
        $categoryIds = is_array($body['categoryIds'] ?? null) ? array_values(array_map('strval', $body['categoryIds'])) : null;

        return new EventInput(
            sent: $sent,
            title: is_string($body['title'] ?? null) ? $body['title'] : null,
            description: is_string($body['description'] ?? null) ? PageText::body($body['description']) : null,
            categoryIds: $categoryIds,
            courseId: is_string($body['courseId'] ?? null) ? $body['courseId'] : null,
            audience: is_string($body['audience'] ?? null) ? EventAudience::from($body['audience']) : null,
            registration: is_string($body['registration'] ?? null) ? EventRegistration::from($body['registration']) : null,
            seats: is_int($body['seats'] ?? null) ? $body['seats'] : null,
            memberPrice: self::money($prices['member'] ?? null),
            nonmemberPrice: self::money($prices['nonmember'] ?? null),
            materialsFee: self::money($prices['materialsFee'] ?? null),
            waiverAsked: is_bool($body['waiverAsked'] ?? null) ? $body['waiverAsked'] : null,
            ageLines: $lines,
            cancelHoursBefore: is_int($body['cancelHoursBefore'] ?? null) ? $body['cancelHoursBefore'] : null,
            refundPercentAfter: is_int($body['refundPercentAfter'] ?? null) ? $body['refundPercentAfter'] : null,
            registrationClosesAt: is_string($body['registrationClosesAt'] ?? null) ? CarbonImmutable::parse($body['registrationClosesAt'])->utc()->toDateTimeImmutable() : null,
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

        return new EventPlaceInput(EventPlaceKind::from((string) $place['kind']), $text('roomId'), $text('onlineLink'), $text('words'));
    }

    /**
     * The meetings sent, as validated, in the order sent; none where none was sent.
     *
     * @param  ApiRequest  $request  The request, validated.
     * @return list<MeetingInput>
     */
    public static function meetings(ApiRequest $request): array
    {
        $meetings = [];
        foreach ((array) $request->validated('meetings', []) as $meeting) {
            $meeting = (array) $meeting;
            $meetings[] = new MeetingInput(
                is_string($meeting['id'] ?? null) ? $meeting['id'] : null,
                CarbonImmutable::parse((string) $meeting['startsAt'])->utc()->toDateTimeImmutable(),
                is_string($meeting['endsAt'] ?? null) ? CarbonImmutable::parse($meeting['endsAt'])->utc()->toDateTimeImmutable() : null,
            );
        }

        return $meetings;
    }

    /**
     * An amount as validated; null for none.
     *
     * @param  array<array-key, mixed>|null  $money  Its fields, checked by the rules, or null.
     */
    private static function money(mixed $money): ?Money
    {
        return is_array($money) ? new Money((int) $money['amount'], (string) $money['currency']) : null;
    }
}
