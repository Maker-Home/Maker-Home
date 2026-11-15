<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Events\EventInput;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\MeetingInput;
use Illuminate\Validation\Validator;

/**
 * The input of making an event (docs/design.md EVT-1, EVT-5, EVT-12, EVT-15, EVT-26, EVT-28, EVT-29): its
 * title and any of its other facts, a previous event to start from, its place and its first meetings.
 * What is left out is filled from the previous event, else from the course, else left empty.
 */
#[Describes('What it is called, one line.', field: 'title')]
#[Describes('What it is, as plain text, every line\'s end kept as a line feed. Left out, it is the previous event\'s or the course\'s, else empty.', field: 'description')]
#[Describes('The public ids of its categories, one to eight, each in use. Left out, they are the previous event\'s; an event with none is refused.', field: 'categoryIds')]
#[Describes('The course a class teaches; null for a general event. A class takes what is left out from its course: the description, the prices, the length of a meeting, the seats and the age lines, which are then the event\'s own.', field: 'courseId')]
#[Describes('A previous event to start from: its course, categories, text, prices, seats, place, audience, how a person comes and its age lines fill what is left out. Its meetings are not taken.', field: 'fromEventId')]
#[Describes('Who it is for. A private event holds its room and is seen by admins alone. Left out, it is for everyone.', field: 'audience')]
#[Describes('How a person comes. With none it is free: its prices are zero and it has no seat limit. With elsewhere it states no price and no limit here. Left out, people register here.', field: 'registration')]
#[Describes('How many people may attend, an instructor never among them; null for no limit.', field: 'seats')]
#[Describes('Its prices before tax, each in the organization\'s currency or refused with currencyRefused; null for none stated, and zero for free. An event for members states no nonmember\'s price.', field: 'prices')]
#[Describes('A member\'s price.', field: 'prices.member')]
#[Describes('A count of minor units, zero or more.', field: 'prices.member.amount')]
#[Describes('An ISO 4217 currency code.', field: 'prices.member.currency')]
#[Describes('A nonmember\'s price.', field: 'prices.nonmember')]
#[Describes('A count of minor units, zero or more.', field: 'prices.nonmember.amount')]
#[Describes('An ISO 4217 currency code.', field: 'prices.nonmember.currency')]
#[Describes('The materials fee, beside either price.', field: 'prices.materialsFee')]
#[Describes('A count of minor units, zero or more.', field: 'prices.materialsFee.amount')]
#[Describes('An ISO 4217 currency code.', field: 'prices.materialsFee.currency')]
#[Describes('Whether it asks the liability waiver. Left out, it does.', field: 'waiverAsked')]
#[Describes('A line for each age band named by the age it starts at, each band once; a band left out comes alone. An age that starts no band is refused with ageBandUnknown.', field: 'ageLines', checkedBeyondRules: true)]
#[Describes('The hours before its first meeting until which a person who cancels is given back everything they paid. Left out, it is the previous event\'s, else the setting eventCancelHoursBefore.', field: 'cancelHoursBefore')]
#[Describes('The share of what was paid given back to a person who cancels after that and before it starts, in whole percent. Left out, it is the previous event\'s, else the setting eventRefundAfterDeadline.', field: 'refundPercentAfter')]
#[Describes('When registration closes, where before the first meeting starts; null, or left out, for when it starts. A moment after the start is read as the start.', field: 'registrationClosesAt')]
#[Describes('Where it is: a room by its id, online with its link, or elsewhere in words, with that one fact. Left out, it is the previous event\'s, or none yet.', field: 'place', checkedBeyondRules: true)]
#[Describes('Which of the three.', field: 'place.kind')]
#[Describes('The room, in use, for a room.', field: 'place.roomId')]
#[Describes('The link, for an online event, given to admins alone.', field: 'place.onlineLink')]
#[Describes('Where it is, one line, for a place elsewhere.', field: 'place.words')]
#[Describes('Its meetings, none overlapping another; each holds its room, and one at a time the room is held is refused with roomClash.', field: 'meetings', checkedBeyondRules: true)]
#[Describes('The meeting\'s start.', field: 'meetings.*.startsAt')]
#[Describes('Its end, after its start. Left out, it is the start and the event\'s length.', field: 'meetings.*.endsAt')]
#[Example(['title' => 'Safety class one', 'categoryIds' => ['Kq7mZx2NvR9tLb4WpY8sHd'], 'audience' => 'members', 'seats' => 6, 'prices' => ['member' => ['amount' => 0, 'currency' => 'USD']], 'place' => ['kind' => 'room', 'roomId' => 'Rm4tLb9WpY8sHdKq7mZx2N']])]
final class CreateEventRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...EventFields::factRules(true),
            'fromEventId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            ...EventFields::placeRules(false),
            ...EventFields::meetingRules(false),
        ];
    }

    /**
     * The checks the rules cannot state.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return EventFields::after($this);
    }

    /**
     * The facts sent.
     */
    public function facts(): EventInput
    {
        return EventFields::input($this);
    }

    /**
     * The previous event to start from; null for none.
     */
    public function fromEventId(): ?string
    {
        $id = $this->validated('fromEventId');

        return is_string($id) ? $id : null;
    }

    /**
     * The place sent; null for none.
     */
    public function place(): ?EventPlaceInput
    {
        return EventFields::place($this);
    }

    /**
     * The meetings sent.
     *
     * @return list<MeetingInput>
     */
    public function meetings(): array
    {
        return EventFields::meetings($this);
    }
}
