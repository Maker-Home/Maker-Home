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
use App\Support\Documents\DocumentText;
use App\Support\EventListings\ListingChoice;
use App\Support\Events\EventAccessInput;
use App\Support\Events\EventInput;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\MeetingInput;
use Illuminate\Validation\Validator;

/**
 * The input of making an event (docs/design.md EVT-1, EVT-5, EVT-12, EVT-15, EVT-26, EVT-28, EVT-29, R570,
 * R392, R412): its facts, a previous event to start from, its place and its first meetings. A general event
 * states its title, text, categories, who can come, whether the agreements of its place are asked, its pricing levels and its seats; a class names
 * its course and is sent none of those, which are its course's. Either may be sent what its registrations open (EVT-34). What is left out is filled from the
 * previous event, else left empty.
 */
#[Describes('What a general event is called, one line; a general event made with none, and none from a previous event, is refused with invalidArgument. A class is never sent it: that is refused with setOnTheCourse.', field: 'title')]
#[Describes('What a general event is. '.DocumentText::DESCRIPTION_MARKDOWN.' Left out, it is the previous event\'s, else empty. A class is never sent it.', field: 'description')]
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
#[Describes(PricingLevelChangeFields::WORDS.' Left out, it is the previous event\'s where one is named, and otherwise follows the setting. Sending it to a class is refused with setOnTheCourse.', field: PricingLevelChangeFields::FIELD, checkedBeyondRules: true)]
#[Describes(PricingLevelChangeFields::ALLOWED_WORDS.' Left out, it is the previous event\'s where one is named, and otherwise true. Sending it to a class is refused with setOnTheCourse.', field: PricingLevelChangeFields::ALLOWED)]
#[Describes(KeepsMaterialsFeeFields::WORDS.' Left out, it is false. A class always asks them, and sending it to a class is refused with setOnTheCourse.', field: KeepsMaterialsFeeFields::FIELD)]
#[Describes(AgreementsAskedFields::EVENT_WORDS.' Left out, it does. A class always asks them, and sending it to a class is refused with setOnTheCourse.', field: 'agreementsAsked')]
#[Describes(EventTermsFields::CANCEL_WORDS.' Left out, it is the course\'s for a class whose course states it, else the previous event\'s, else the setting\'s.', field: EventTermsFields::CANCEL_HOURS)]
#[Describes(EventTermsFields::CANCELLATION_FEE_WORDS.' Left out, it is the course\'s for a class whose course states it, else the previous event\'s, else the setting\'s.', field: EventTermsFields::CANCELLATION_FEE)]
#[Describes(EventTermsFields::CLOSES_WORDS.' Left out, it is the course\'s for a class whose course states it, else the previous event\'s, else the setting\'s.', field: EventTermsFields::CLOSES_HOURS)]
#[Describes('How many guests one registration may bring, 0 to 8. Left out, it is the previous event\'s, or 0. Taken only by an event registered for here, with nothing to pay, no agreements asked and every age alone.', field: 'guestLimit')]
#[Describes('Where it is: in areas, which its meetings name, online with its link, or elsewhere in words, with that one fact. Left out, it is the previous event\'s, or none yet.', field: 'place', checkedBeyondRules: true)]
#[Describes('Which of the three.', field: 'place.type')]
#[Describes('The link, for an online event, given to admins alone.', field: 'place.onlineLink')]
#[Describes('Where it is, one line, for a place elsewhere.', field: 'place.words')]
#[Describes('Its meetings, none overlapping another; each holds the areas it names.', field: 'meetings', checkedBeyondRules: true)]
#[Describes(EventFields::DOUBLE_BOOKING_WORDS, field: 'allowDoubleBooking')]
#[Describes('The meeting\'s start.', field: 'meetings.*.startsAt')]
#[Describes('Its end, after its start. Left out, it is the start and the event\'s length, a class\'s its course\'s; with no length it is refused with invalidArgument.', field: 'meetings.*.endsAt')]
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
#[Describes(EventAccessFields::WORDS.' Left out, a class takes its course\'s, an event started from a previous one takes that event\'s, and any other opens no place, from a quarter of an hour before each meeting to a quarter of an hour after, with an outside door that waits for an instructor.', field: 'access')]
#[Describes(EventAccessFields::AREAS_WORDS, field: 'access.areaIds')]
#[Describes(EventAccessFields::AREA_ID_WORDS, field: 'access.areaIds.*')]
#[Describes(EventAccessFields::TOOLS_WORDS, field: 'access.tools', checkedBeyondRules: true)]
#[Describes(EventAccessFields::TOOL_ID_WORDS, field: 'access.tools.*.toolId')]
#[Describes(EventAccessFields::INSTRUCTOR_FIRST_WORDS, field: 'access.tools.*.instructorFirst')]
#[Describes(EventAccessFields::TOOL_UNLOCK_SECONDS_WORDS, field: 'access.tools.*.unlockSeconds')]
#[Describes(EventAccessFields::STARTS_BEFORE_WORDS, field: 'access.startsBeforeSeconds')]
#[Describes(EventAccessFields::ENDS_AFTER_WORDS, field: 'access.endsAfterSeconds')]
#[Describes(EventAccessFields::OUTSIDE_DOORS_WORDS, field: 'access.instructorFirstAtOutsideDoors')]
#[Describes(EventAccessFields::UNLOCK_AREAS_WORDS, field: 'access.unlockAreas', checkedBeyondRules: true)]
#[Describes(EventAccessFields::UNLOCK_AREA_ID_WORDS, field: 'access.unlockAreas.*.areaId')]
#[Describes(EventAccessFields::UNLOCK_SECONDS_WORDS, field: 'access.unlockAreas.*.unlockSeconds')]
#[NamedInput(EventAccessFields::FIELD, EventAccessFields::SCHEMA)]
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
            ...EventFields::detailRules(),
            ...ListedItemFields::rules(),
            'fromEventId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            ...EventFields::placeRules(false),
            ...EventFields::meetingRules(false),
            ...EventFields::doubleBookingRules(),
            ...EventFields::listingChoiceRules(),
            ...EventAccessFields::rules(true),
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
        return [
            ...EventFields::after($this),
            EventAccessFields::FIELD.'.tools' => EventAccessFields::after($this, true),
            EventAccessFields::FIELD.'.unlockAreas' => EventAccessFields::unlockAfter($this, true),
        ];
    }

    /**
     * What its registrations open, as sent; null where it was not sent.
     */
    public function access(): ?EventAccessInput
    {
        return EventAccessFields::input($this, true);
    }

    /**
     * The facts sent.
     */
    public function getDetails(): EventInput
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
