<?php

declare(strict_types=1);

namespace App\Http\Requests\TeachingOffers;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Events\EventFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\TeachingOffers\TeachingOfferAcceptance;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;

/**
 * The input of accepting an offer to teach (docs/design.md EVT-18, EVT-25): for an offer for a course, the
 * start of the draft class made of it, its end, the area it is held in and whether a double booking of
 * that area is saved; for an offer for a class, nothing.
 */
#[Describes('For an offer for a course, when the class made of it starts, often one of the starts offered. Needed for an offer for a course, and refused for one for a class: either is answered as malformed.', field: 'startsAt')]
#[Describes('When it ends, after it starts. Left out, the start and the course\'s length.', field: 'endsAt', checkedBeyondRules: true)]
#[Describes('The area the class is held in, not retired. Left out, it has no place yet.', field: 'areaId')]
#[Describes(EventFields::DOUBLE_BOOKING_WORDS, field: 'allowDoubleBooking')]
#[Example(['startsAt' => '2030-05-04T18:00:00Z', 'endsAt' => '2030-05-04T21:00:00Z', 'areaId' => 'Ar4tLb9WpY8sHdKq7mZx2N'])]
final class AcceptTeachingOfferRequest extends ApiRequest
{
    /** The fields this request takes, as {@see acceptance()} reports which were sent. */
    private const array FIELDS = ['startsAt', 'endsAt', 'areaId', 'allowDoubleBooking'];

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'startsAt' => ['sometimes', 'string', EventFields::MOMENT_FORMATS],
            'endsAt' => ['sometimes', 'string', EventFields::MOMENT_FORMATS],
            'areaId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            ...EventFields::doubleBookingRules(),
        ];
    }

    /**
     * The check that an end comes with a start, after it.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'endsAt' => function (Validator $validator): void {
                $start = $this->input('startsAt');
                $end = $this->input('endsAt');
                if (! $validator->errors()->isEmpty() || ! is_string($end)) {
                    return;
                }
                if (! is_string($start)) {
                    $validator->errors()->add('endsAt', 'Give the start as well.');
                } elseif (CarbonImmutable::parse($end) <= CarbonImmutable::parse($start)) {
                    $validator->errors()->add('endsAt', 'The end must be after the start.');
                }
            },
        ];
    }

    /**
     * How the offer is accepted.
     */
    public function acceptance(): TeachingOfferAcceptance
    {
        $moment = fn (string $field): ?\DateTimeImmutable => is_string($this->validated($field)) ? CarbonImmutable::parse((string) $this->validated($field))->utc()->toDateTimeImmutable() : null;
        $areaId = $this->validated('areaId');

        return new TeachingOfferAcceptance(
            array_values(array_filter(self::FIELDS, fn (string $field): bool => $this->has($field))),
            $moment('startsAt'),
            $moment('endsAt'),
            is_string($areaId) ? $areaId : null,
            EventFields::allowDoubleBooking($this),
        );
    }
}
