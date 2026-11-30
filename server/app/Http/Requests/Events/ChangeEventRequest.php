<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Enums\Events\EventRange;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Courses\WhoCanComeFields;
use App\Http\Requests\Items\ListedItemFields;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use App\Support\Contract\PartOf;
use App\Support\EventGround\EventAccessInput;
use App\Support\EventListings\ListingChoice;
use App\Support\Events\EventInput;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of changing an event's facts (docs/design.md EVT-1, EVT-5, EVT-12, EVT-15, EVT-28, EVT-29): only
 * the facts sent change, and a change that sends none is refused. What its registrations open (EVT-34, EVT-39)
 * is one of them, sent whole in the one shape a course's is. Its times and its place change with
 * setEventMeetings alone. Which events of its run it changes is a choice beside the facts, and no fact.
 */
#[MinimumFields(1)]
#[Describes('Only the facts sent are changed.')]
#[Describes('What a general event is called, one line. A class is never sent it: that is refused with setOnTheCourse.', field: 'title')]
#[Describes('What a general event is, as plain text, whole. A class is never sent it.', field: 'description')]
#[Describes('The public ids of a general event\'s categories, one to eight; a retired one it names already may stay. A class is never sent them.', field: 'categoryIds')]
#[Describes('The course a class teaches; null for a general event. It changes only while the event is not published, or it is refused with courseFixed. An event given a course drops its own pricing levels and seats and reads its course\'s; an event made general starts from its course\'s name, text, categories, who can come, whether agreements are asked, copies of its pricing levels, length and seats where the call sends none.', field: 'courseId')]
#[Describes('Whether it is a private use of an area. A published event is never made private: that is refused with privateNotPublished.', field: 'private')]
#[Describes('A word for this one event, as plain text; null or empty takes it away.', field: 'note')]
#[Describes(WhoCanComeFields::WORDS, field: 'whoCanCome')]
#[Describes(WhoCanComeFields::AUDIENCE_WORDS, field: 'whoCanCome.audience')]
#[Describes(WhoCanComeFields::LINES_WORDS, field: 'whoCanCome.ageLines', checkedBeyondRules: true)]
#[Describes(WhoCanComeFields::FROM_AGE_WORDS, field: 'whoCanCome.ageLines.*.fromAge')]
#[Describes(WhoCanComeFields::LINE_WORDS, field: 'whoCanCome.ageLines.*.line')]
#[NamedInput(WhoCanComeFields::FIELD, WhoCanComeFields::SCHEMA)]
#[Describes('How a person comes. With none the prices of its levels are zero and it has no seat limit.', field: 'registration')]
#[Describes('How many people may attend a general event; null for no limit. A class is never sent it: that is refused with setOnTheCourse.', field: 'seats')]
#[Describes(ListedItemFields::WORDS.' Left out, it is unchanged. A class is never sent it: its items are its course\'s, and sending it is refused with setOnTheCourse.', field: ListedItemFields::FIELD)]
#[Describes(ListedItemFields::ID_WORDS, field: ListedItemFields::FIELD.'.*')]
#[Describes(PricingLevelChangeFields::WORDS.' A registration already made follows it from now. A class is never sent it: it is its course\'s, and sending it is refused with setOnTheCourse.', field: PricingLevelChangeFields::FIELD)]
#[Describes(KeepsMaterialsFeeFields::WORDS.' A registration already made follows it from now. A class is never sent it: it is its course\'s, and sending it is refused with setOnTheCourse.', field: KeepsMaterialsFeeFields::FIELD)]
#[Describes(AgreementsAskedFields::EVENT_WORDS.' A class is never sent it: it is its course\'s, and sending it is refused with setOnTheCourse.', field: 'agreementsAsked')]
#[Describes('The hours before its first meeting until which a person who cancels is given back everything they paid.', field: 'cancelHoursBefore')]
#[Describes('The share of what was paid given back to a person who cancels after that and before it starts, in whole percent.', field: 'refundPercentAfter')]
#[Describes('When registration closes, where before the first meeting starts; null for when it starts. A moment after the start is read as the start.', field: 'registrationClosesAt')]
#[Describes('How many guests one registration may bring, 0 to 8. Taken only by an event registered for here, with nothing to pay, no agreements asked and every age alone.', field: 'guestLimit')]
#[Describes('How its waiting list gives out a seat that frees: everyone, where each person waiting is told and whoever signs up first has it, or inTurn, where it is offered to the next in line. Null follows the organization\'s default. Left out, it stays as it is.', field: 'waitlistMode')]
#[Describes(EventFields::LISTING_CHOICES_WORDS.' Left out, the choices stay as they are.', field: 'listingChoices', checkedBeyondRules: true)]
#[Describes('The place, by the id listEventPublishers gives it.', field: 'listingChoices.*.publisherId')]
#[Describes(EventAccessFields::WORDS.' Left out, it is unchanged.', field: 'access')]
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
#[Describes('Which events: thisEvent, the default, for the event alone; thisAndFollowing for it and every event of its run that starts after it; allEvents for every event of its run that has not started. Each is given the facts sent as one event is. An event that has started, is canceled or holds attendance is left as it is, and one refusal changes none of them. The other two are refused for an event of no run, with listingChoices, which are set on the first event of the run, and with a moment in registrationClosesAt, which is set on each event. A range with no fact is refused.', field: 'range', checkedBeyondRules: true)]
#[Describes('Whether the event is posted there.', field: 'listingChoices.*.posted')]
#[Describes(PricingLevelFields::WORDS.' A class is never sent them: its levels are its course\'s, and sending them is refused with setOnTheCourse. Left out, they are unchanged.', field: PricingLevelFields::FIELD)]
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
final class ChangeEventRequest extends ApiRequest
{
    /**
     * The fields, each optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...EventFields::factRules(), ...ListedItemFields::rules(), ...EventFields::listingChoiceRules(), ...EventAccessFields::rules(true), 'range' => ['sometimes', Rule::enum(EventRange::class)]];
    }

    /**
     * Which events; this event alone where it is left out.
     */
    public function range(): EventRange
    {
        return EventRange::from((string) $this->validated('range', EventRange::ThisEvent->value));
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
            'range' => function (Validator $validator): void {
                $body = $this->json()->all();
                if (array_key_exists('range', $body) && count($body) === 1) {
                    $validator->errors()->add('*', 'The change names no field.');
                }
                if (array_key_exists('listingChoices', $body) && ($body['range'] ?? EventRange::ThisEvent->value) !== EventRange::ThisEvent->value) {
                    $validator->errors()->add('listingChoices', 'Where a run is posted is set on its first event.');
                }
                if (($body['registrationClosesAt'] ?? null) !== null && ($body['range'] ?? EventRange::ThisEvent->value) !== EventRange::ThisEvent->value) {
                    $validator->errors()->add('registrationClosesAt', 'When registration closes is set on each event.');
                }
            },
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
    public function facts(): EventInput
    {
        return EventFields::input($this);
    }
}
