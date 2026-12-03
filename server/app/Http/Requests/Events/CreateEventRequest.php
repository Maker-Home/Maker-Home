<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Courses\WhoCanComeFields;
use App\Http\Requests\Items\ListedItemFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\Contract\PartOf;
use App\Support\EventListings\ListingChoice;
use App\Support\Events\EventInput;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\MeetingInput;
use Illuminate\Validation\Validator;

/**
 * The input of making an event (docs/design.md EVT-1, EVT-5, EVT-12, EVT-15, EVT-26, EVT-28, EVT-29, R570,
 * R392, R412): its facts, a previous event to start from, its place and its first meetings. A general event
 * states its title, text, categories, who can come, whether the agreements of its place are asked, its pricing levels and its seats; a class names
 * its course and is sent none of those, which are its course's. What is left out is filled from the
 * previous event, else left empty.
 */
#[Describes('What a general event is called, one line; a general event made with none, and none from a previous event, is refused with malformed. A class is never sent it: that is refused with setOnTheCourse.', field: 'title')]
#[Describes('What a general event is, as plain text, every line\'s end kept as a line feed. Left out, it is the previous event\'s, else empty. A class is never sent it.', field: 'description')]
#[Describes('The public ids of a general event\'s categories, one to eight, each in use. Left out, they are the previous event\'s; a general event with none is refused. A class is never sent them: it is listed under its course\'s.', field: 'categoryIds')]
#[Describes('The course a class teaches; null for a general event. A class\'s name, text, categories, who can come, whether the agreements of its place are asked, pricing levels, length of a meeting and seats are read from the course whenever they are asked, so a change on the course holds for the class at once.', field: 'courseId')]
#[Describes('A previous event to start from: its course, place, terms, how a person comes and whether it is private fill what is left out, and for a general event its title, text, categories, who can come, whether the agreements of its place are asked, copies of its pricing levels, length and seats. Its meetings and its note are not taken.', field: 'fromEventId')]
#[Describes('Whether it is a private use of an area: it holds its area, is seen by admins alone and is never published. Left out, it is not.', field: 'private')]
#[Describes('A word for this one event, as plain text, shown with it; null or left out for none.', field: 'note')]
#[Describes(WhoCanComeFields::WORDS, field: 'whoCanCome')]
#[Describes(WhoCanComeFields::AUDIENCE_WORDS, field: 'whoCanCome.audience')]
#[Describes(WhoCanComeFields::LINES_WORDS, field: 'whoCanCome.ageLines', checkedBeyondRules: true)]
#[Describes(WhoCanComeFields::FROM_AGE_WORDS, field: 'whoCanCome.ageLines.*.fromAge')]
#[Describes(WhoCanComeFields::LINE_WORDS, field: 'whoCanCome.ageLines.*.line')]
#[NamedInput(WhoCanComeFields::FIELD, WhoCanComeFields::SCHEMA)]
#[Describes('How a person comes. With none it is free: the prices of its levels are zero and it has no seat limit. Left out, people register here.', field: 'registration')]
#[Describes('How many people may attend a general event, an instructor never among them; null for no limit. A class is never sent it: its seats are its course\'s, and sending them is refused with setOnTheCourse.', field: 'seats')]
#[Describes(ListedItemFields::WORDS.' Left out, it lists those of the previous event where that is a general event, else none. A class is never sent it: its items are its course\'s, and sending it is refused with setOnTheCourse.', field: ListedItemFields::FIELD)]
#[Describes(ListedItemFields::ID_WORDS, field: ListedItemFields::FIELD.'.*')]
#[Describes(PricingLevelChangeFields::WORDS.' Left out, a person may not change it. A class is never sent it: it is its course\'s, and sending it is refused with setOnTheCourse.', field: PricingLevelChangeFields::FIELD)]
#[Describes(KeepsMaterialsFeeFields::WORDS.' Left out, it is false. A class is never sent it: it is its course\'s, and sending it is refused with setOnTheCourse.', field: KeepsMaterialsFeeFields::FIELD)]
#[Describes(AgreementsAskedFields::EVENT_WORDS.' Left out, it does. A class is never sent it: it is its course\'s, and sending it is refused with setOnTheCourse.', field: 'agreementsAsked')]
#[Describes('The hours before its first meeting until which a person who cancels is given back everything they paid. Left out, it is the previous event\'s, else the setting eventCancelHoursBefore.', field: 'cancelHoursBefore')]
#[Describes('The share of what was paid given back to a person who cancels after that and before it starts, in whole percent. Left out, it is the previous event\'s, else the setting eventRefundAfterDeadline.', field: 'refundPercentAfter')]
#[Describes('When registration closes, where before the first meeting starts; null, or left out, for when it starts. A moment after the start is read as the start.', field: 'registrationClosesAt')]
#[Describes('How many guests one registration may bring, 0 to 8. Left out, it is the previous event\'s, or 0. Taken only by an event registered for here, with nothing to pay, no agreements asked and every age alone.', field: 'guestLimit')]
#[Describes('Where it is: in areas, which its meetings name, online with its link, or elsewhere in words, with that one fact. Left out, it is the previous event\'s, or none yet.', field: 'place', checkedBeyondRules: true)]
#[Describes('Which of the three.', field: 'place.type')]
#[Describes('The link, for an online event, given to admins alone.', field: 'place.onlineLink')]
#[Describes('Where it is, one line, for a place elsewhere.', field: 'place.words')]
#[Describes('Its meetings, none overlapping another; each holds the areas it names.', field: 'meetings', checkedBeyondRules: true)]
#[Describes(EventFields::DOUBLE_BOOKING_WORDS, field: 'allowDoubleBooking')]
#[Describes('The meeting\'s start.', field: 'meetings.*.startsAt')]
#[Describes('Its end, after its start. Left out, it is the start and the event\'s length, a class\'s its course\'s; with no length it is refused with malformed.', field: 'meetings.*.endsAt')]
#[Describes(EventFields::MEETING_AREAS_WORDS, field: 'meetings.*.areas')]
#[Describes(EventFields::MEETING_AREA_ID_WORDS, field: 'meetings.*.areas.*.areaId')]
#[Describes(EventFields::MEETING_AREA_STARTS_WORDS, field: 'meetings.*.areas.*.startsAt')]
#[Describes(EventFields::MEETING_AREA_ENDS_WORDS, field: 'meetings.*.areas.*.endsAt')]
#[Example(['title' => 'Open evening', 'categoryIds' => ['Kq7mZx2NvR9tLb4WpY8sHd'], 'whoCanCome' => ['audience' => 'members', 'ageLines' => []], 'seats' => 6, 'pricingLevels' => [['memberPrice' => ['amount' => 0, 'currency' => 'USD']]], 'place' => ['type' => 'area'], 'meetings' => [['startsAt' => '2030-05-04T18:00:00Z', 'endsAt' => '2030-05-04T21:00:00Z', 'areas' => [['areaId' => 'Ar4tLb9WpY8sHdKq7mZx2N', 'startsAt' => '2030-05-04T18:00:00Z', 'endsAt' => '2030-05-04T19:00:00Z'], ['areaId' => 'Hd8sWpY4tLb9Kq7mZx2NvR']]]]])]
#[Describes('How its waiting list gives out a seat that frees: everyone, where each person waiting is told and whoever signs up first has it, or inTurn, where it is offered to the next in line. Null follows the organization\'s default. Left out, the event follows the organization\'s default.', field: 'waitlistMode')]
#[Describes(EventFields::LISTING_CHOICES_WORDS.' Left out, it is the choices of the previous event, else none, and each place follows its default.', field: 'listingChoices', checkedBeyondRules: true)]
#[Describes('The place, by the id listEventPublishers gives it.', field: 'listingChoices.*.publisherId')]
#[Describes('Whether the event is posted there.', field: 'listingChoices.*.posted')]
#[Describes(PricingLevelFields::WORDS.' A class is never sent them: its levels are its course\'s, and sending them is refused with setOnTheCourse. Left out, a general event has one level with no price set.', field: PricingLevelFields::FIELD)]
#[Describes(PricingLevelFields::ID_WORDS, field: PricingLevelFields::FIELD.'.*.id')]
#[Describes(PricingLevelFields::NAME_WORDS, field: PricingLevelFields::FIELD.'.*.name')]
#[Describes(PricingLevelFields::DESCRIPTION_WORDS, field: PricingLevelFields::FIELD.'.*.description')]
#[Describes(PricingLevelFields::MEMBER_WORDS, field: PricingLevelFields::FIELD.'.*.memberPrice')]
#[Describes(PricingLevelFields::AMOUNT_WORDS, field: PricingLevelFields::FIELD.'.*.memberPrice.amount')]
#[Describes(PricingLevelFields::CURRENCY_WORDS, field: PricingLevelFields::FIELD.'.*.memberPrice.currency')]
#[Describes(PricingLevelFields::NONMEMBER_WORDS, field: PricingLevelFields::FIELD.'.*.nonmemberPrice')]
#[Describes(PricingLevelFields::AMOUNT_WORDS, field: PricingLevelFields::FIELD.'.*.nonmemberPrice.amount')]
#[Describes(PricingLevelFields::CURRENCY_WORDS, field: PricingLevelFields::FIELD.'.*.nonmemberPrice.currency')]
#[Describes(PricingLevelFields::MATERIALS_WORDS, field: PricingLevelFields::FIELD.'.*.materialsFee')]
#[Describes(PricingLevelFields::AMOUNT_WORDS, field: PricingLevelFields::FIELD.'.*.materialsFee.amount')]
#[Describes(PricingLevelFields::CURRENCY_WORDS, field: PricingLevelFields::FIELD.'.*.materialsFee.currency')]
#[Describes(PricingLevelFields::LIMIT_WORDS, field: PricingLevelFields::FIELD.'.*.limit')]
#[NamedInput(PricingLevelFields::FIELD.'.*', PricingLevelFields::SCHEMA)]
#[PartOf('pricingLevels.*.id', 'eventId')]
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
            ...EventFields::factRules(),
            ...ListedItemFields::rules(),
            'fromEventId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            ...EventFields::placeRules(false),
            ...EventFields::meetingRules(false),
            ...EventFields::doubleBookingRules(),
            ...EventFields::listingChoiceRules(),
        ];
    }

    /**
     * Where it is posted; null where that was not sent.
     *
     * @return ?list<ListingChoice>
     */
    public function listingChoices(): ?array
    {
        return EventFields::listingChoices($this);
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

    /**
     * Whether a double booking is saved.
     */
    public function allowDoubleBooking(): bool
    {
        return EventFields::allowDoubleBooking($this);
    }
}
