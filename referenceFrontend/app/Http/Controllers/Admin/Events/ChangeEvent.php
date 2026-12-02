<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\EventAccessInput;
use App\ApiClient\EventPayArrangement;
use App\ApiClient\EventRange;
use App\ApiClient\EventRegistration;
use App\ApiClient\EventState;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\RepeatedEvents;
use App\ApiClient\RepeatEventRequest;
use App\ApiClient\SetEventLinksRequest;
use App\ApiClient\SetEventMeetingsRequest;
use App\Http\Controllers\Admin\InstructorPay\PayArrangementInput;
use App\Http\Controllers\Admin\Store\ListedItemsChoice;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Events\EventAccessFields;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/events/{eventId}`: the Save of the event's page, which is its form (docs/design.md W-39
 * step 5, EVT-15, EVT-34, D317; {@see ShowEvent}), sending only what was typed otherwise than the form was
 * drawn with; a form sent with nothing changed calls nothing. Its calls go in one order, each with the version tag the call before it answered
 * ({@see SeveralCallSave}):
 *
 * 1. For a general event, the tax class of its seat and of its materials fee, each where the form drew it and
 *    the class chosen is not the one drawn ({@see EventTaxClasses}). It asks a recent reauthentication, so it
 *    goes first and nothing is saved before its dialog, drawn over the page, whose one answer sends the form
 *    again.
 * 2. Its times and location (setEventMeetings, EVT-15, EVT-25), where a time or the place differs from what
 *    the form drew ({@see EventInput::meetingsChanged()}), with the reason for a published event. It goes
 *    before the facts, so a double booking saves nothing after the tax classes: the page comes back with
 *    the server's words at the place and Book anyway beside them, which sends the form again with the double
 *    booking allowed. A refusal of the range is drawn at the times ({@see onTheTimes()}).
 * 3. The facts (changeEvent, {@see EventInput}), with what a registration lets its holder into
 *    ({@see EventAccessFields}) among them, sent whole where it differs from what the form drew, for an
 *    event people register for here. It follows the range chosen, as the other facts do.
 * 4. Its links (setEventLinks, EVT-11, {@see EventLinksInput}), the list whole, where the group Links was
 *    drawn and the list sent differs from the one drawn. It follows the range chosen, as the facts do, and
 *    a refusal of the range, or of a range the person may not set every event of, is drawn at the choice
 *    ({@see linksOnTheRange()}).
 * 5. How the instructors of a class are paid (INS-3, {@see PayArrangementInput}), where the group Instructor
 *    pay was drawn and changed, and only while This event is chosen: setEventPayArrangement with the chosen
 *    type's fields alone and each instructor's percent, or clearEventPayArrangement where From the course
 *    was ticked on a class that had its own. Its answer carries no tag of the event, so nothing that needs
 *    a tag may follow it: a class sends no picture.
 * 6. Its picture (EVT-42, {@see EventPictureInput}), a general event's alone, since a class's is its course's:
 *    a file chosen is set, the tick removes it.
 * 7. How it repeats (repeatEvent), where a rule is chosen on an event of no run, last, so its repeats take
 *    everything above, with the form's idempotency key; it takes no tag. An event of a run draws its rule
 *    disabled and sends none.
 *
 * For an event of a run, the facts, the access, the links and the times go to this event, this and following
 * events, or all events of the run, as the form's choice sent it (EVT-15). Each group is read only where
 * {@see EventFieldsOpen} says it is open to the person, the one place the page asks too: the times, the
 * location, the repeat, the event's own fields, its access, where it is posted and its picture for a person
 * who may change the event, its tax classes and its Store items for one who may also set them, the pay for
 * one who may set it, and the links where the event's answer says the person may set them, read again for
 * that where the links are sent. The page draws each disabled for anyone else. A change of a group posted
 * anyway by a person known not to be allowed it is answered as its disabled controls would be, and nothing is
 * sent ({@see FormOutcome::notPermitted()}); where nothing is known, a group closed on the page is not read. A time, a
 * place or a rule, a window or a door's time that cannot be sent, an amount or a percent of the pay that
 * cannot be read, and a file that did not arrive or a file with the tick, are refused before anything is
 * sent. A refusal with nothing saved yet comes back to the event's page in the server's words, with what was typed;
 * one after an earlier call saved comes back with the refusal at its field and the line that the other
 * changes were saved, or that some were and the rest is to be sent again where a call or the picture was
 * still to come, with what was typed where it was not saved, and otherwise drawn from the event as it
 * now stands ({@see SeveralCallSave::refusedAfterSaving()}); where the times were saved, they are drawn as
 * saved ({@see TIMES_SAVED}), and the form says they were, and, for a published event, that the people
 * registered were told. For an event of a run that is posted, its tax classes and its picture are this
 * event's alone. A press of "+ Add meeting" or a meeting's Remove sent with script off saves nothing and
 * draws the form again with one row more or one row less ({@see FormOutcome::rowsChanged()}).
 */
final readonly class ChangeEvent
{
    /** The form's name on its page. */
    public const string FORM = 'eventFacts';

    /**
     * The name under which the form keeps, for its next drawing, that its times and location were saved, so
     * that they are drawn as the event now holds them; with `words`, what it then says above it.
     */
    public const string TIMES_SAVED = 'eventTimesSaved';

    /** What the form says, above a later refusal, where the times and location of an event not published were saved. */
    public const string TIMES_SAVED_WORDS = 'The times and location were saved.';

    /** What it says where those of a published event were saved, of which the server has told the people registered. */
    public const string TIMES_SAVED_TOLD = 'The times and location were saved, and the people registered were told of the change.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  Gives the organization's currency, and reads the times typed.
     * @param  UrlGenerator  $urls  The event's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  The refusal of a later call, for the form's page.
     * @param  RefusalsForPeople  $refusals  A refusal of a later call as a person reads it.
     * @param  FileUploads  $uploads  The one reader of the picture chosen.
     * @param  EventTaxClasses  $taxClasses  The tax class of the event's own lines.
     * @param  EventFieldsOpen  $open  Which groups of the form are open to the person.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private FileUploads $uploads,
        private EventTaxClasses $taxClasses,
        private EventFieldsOpen $open,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $page = $this->urls->route('admin.events.show', ['eventId' => $eventId, ...OpenedFrom::keptOrSent($request)]);
        $form = $page;
        $manages = $this->open->own();
        $itemsWithoutPermission = ListedItemsChoice::toSend($request) !== null && $this->open->itemsKnownNotPermitted();
        if (! $this->open->items()) {
            // Store items the person may not choose are not read, whatever is posted.
            $request->request->remove(ListedItemsChoice::DRAWN);
        }
        $pressed = FormInput::text($request, EventInput::SAVE_RANGE);
        if ($pressed !== '') {
            // The Save pressed says which events, whatever the choice says.
            $request->merge([EventInput::RANGE => $pressed]);
        }
        $input = new EventInput($request, $this->time);
        // The picture is read first, which takes its file out of the request, so nothing flashed carries it.
        $picture = EventPictureInput::of($request, true, $this->uploads);
        $rows = $this->outcome->rowsChanged($request, self::FORM, $form);
        if ($rows !== null) {
            return $rows;
        }
        if ($itemsWithoutPermission || $this->postedWithoutPermission($request, $input, $picture)) {
            return $this->outcome->notPermitted($request, self::FORM, $form);
        }
        $general = $manages && $input->isGeneral();
        $early = $general ? $picture->refusedBeforeSending() : null;
        if ($early !== null) {
            return $this->outcome->refused($request, $early, 'changeEvent', self::FORM, $form);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeEvent', self::FORM, $form);
        }
        $times = $manages && $input->timesDrawn();
        $meetings = $times && $input->meetingsChanged() ? $input->toMeetings() : null;
        $repeat = $times && $input->repeats() ? $input->toRepeat($input->firstStart()) : null;
        if ($meetings instanceof Refusal) {
            return $this->unsendable($request, EventInput::together($meetings, $repeat instanceof Refusal ? $repeat : null), 'setEventMeetings', $form, $general ? $picture : null);
        }
        if ($repeat instanceof Refusal) {
            return $this->unsendable($request, $repeat, 'repeatEvent', $form, $general ? $picture : null);
        }
        $access = $manages ? $this->accessToSet($request) : null;
        if ($access instanceof Refusal) {
            return $this->unsendable($request, $access, 'changeEvent', $form, $general ? $picture : null);
        }
        $change = $manages ? $input->toChange($access ?? Omitted::Field) : null;
        if ($change instanceof Refusal) {
            return $this->unsendable($request, $change, 'changeEvent', $form, $general ? $picture : null);
        }
        $links = $this->linksToSet($request, $input, $eventId);
        if ($links === false) {
            return $this->outcome->notPermitted($request, self::FORM, $form);
        }
        if ($links instanceof Refusal) {
            return $this->unsendable($request, $links, 'setEventLinks', $form, $general ? $picture : null);
        }
        $pay = $this->payToSet($request, $input, $general);
        if ($pay instanceof Refusal) {
            return $this->unsendable($request, $pay, 'setEventPayArrangement', $form, null);
        }
        $lines = $general && $this->open->tax() ? $this->taxClasses->toSetOnChange($request) : [];
        $save = new SeveralCallSave($etag, count($lines) + count(array_filter([$meetings, $change, $links, $pay, $repeat], static fn (mixed $call): bool => $call !== null)), $general && $picture->toSend() ? 1 : 0);
        foreach ($lines as $chosen) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->setEventTaxClass($eventId, $chosen['line'], $chosen['body'], $tag)));
            if ($refused !== null) {
                $back = $save->refusedAfterSaving($request, $this->outcome, $this->refusals->forPerson(EventTaxClasses::onItsField($refused, $chosen['line'], $chosen['level']), 'setEventTaxClass'), self::FORM, $form)
                    ?? $this->taxClasses->refusedOnForm($request, $refused, $chosen['line'], $eventId, self::FORM, $form, $chosen['level']);
                $picture->chooseAgain($this->feedback, self::FORM);

                return $back;
            }
        }
        $timesSaved = null;
        if ($meetings instanceof SetEventMeetingsRequest) {
            $moved = null;
            $refused = $save->call(function (string $tag) use ($eventId, $meetings, &$moved): Refusal|string {
                $moved = $this->api->setEventMeetings($eventId, $meetings, $tag);

                return self::tagOf($moved);
            });
            if ($refused !== null) {
                return $this->refusedLater($request, $save, self::onTheTimes($refused), 'setEventMeetings', $form, $general ? $picture : null, null);
            }
            $timesSaved = $moved instanceof CalendarEvent && $moved->state === EventState::Published ? self::TIMES_SAVED_TOLD : self::TIMES_SAVED_WORDS;
        }
        if ($change !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->changeEvent($eventId, $change, $tag)));
            if ($refused !== null) {
                return $this->refusedLater($request, $save, $refused, 'changeEvent', $form, $general ? $picture : null, $timesSaved);
            }
        }
        if ($links !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->setEventLinks($eventId, $links, $tag)));
            if ($refused !== null) {
                return $this->refusedLater($request, $save, self::linksOnTheRange($refused, $links), 'setEventLinks', $form, $general ? $picture : null, $timesSaved);
            }
        }
        if ($pay !== null) {
            $operation = $pay->fromCourse ? 'clearEventPayArrangement' : 'setEventPayArrangement';
            $refused = $save->call(fn (string $tag): Refusal|string => self::payTagOf($pay->fromCourse ? $this->api->clearEventPayArrangement($eventId, $tag) : $this->api->setEventPayArrangement($eventId, $pay->toEvent(), $tag), $tag));
            if ($refused !== null) {
                return $this->refusedLater($request, $save, $refused, $operation, $form, null, $timesSaved);
            }
        }
        $sent = $general ? $picture->sendPicture($eventId, $save->etag(), $this->api, $this->refusals) : null;
        if ($sent instanceof ShownRefusal) {
            $this->keepTimesSaved($timesSaved);
            $back = $save->fileRefusedAfterSaving($request, $this->outcome, $sent, self::FORM, $form);
            if ($back === null) {
                $this->feedback->refused($sent, self::FORM);
                if ($repeat !== null) {
                    // The rule chosen was not sent: it is drawn again as typed.
                    $request->flashExcept(['_token', RecordTags::FIELD]);
                }
            }

            return $back ?? new RedirectResponse($form, 303);
        }
        if (is_string($sent)) {
            // The picture's answer carries no tag the save needs: the repeat, which follows it, takes none.
            $save->fileSaved($save->etag());
        }
        $repeated = null;
        if ($repeat instanceof RepeatEventRequest) {
            // It takes no tag, so it answers the save the tag it was given; a refusal of it keeps what was typed.
            $made = null;
            $refused = $save->call(function (string $tag) use ($eventId, $repeat, $request, &$made): Refusal|string {
                $made = $this->api->repeatEvent($eventId, $repeat, FormInput::text($request, IdempotencyKeys::FIELD));

                return $made instanceof Refusal ? $made : $tag;
            });
            if ($refused !== null) {
                return $this->refusedLater($request, $save, self::onRepeat($refused), 'repeatEvent', $form, null, $timesSaved);
            }
            $repeated = $made instanceof RepeatedEvents ? self::repeated($repeat, $made) : null;
        }

        $range = $input->range();
        $several = ($change !== null || $meetings !== null || $links !== null) && in_array($range, [EventRange::ThisAndFollowing, EventRange::AllEvents], true);
        $words = match (true) {
            $several => 'The events were changed.',
            $lines !== [] || $meetings !== null || $change !== null || $links !== null || $pay !== null => 'The event was changed.',
            default => $sent,
        };

        return $this->outcome->done($request, $page, trim(($words ?? '').' '.($repeated ?? '')) ?: 'Nothing was changed.');
    }

    /**
     * What the page says once the repeats are made: how many events were created, or, for a repeat that
     * never ends, that the event now repeats.
     *
     * @param  RepeatEventRequest  $repeat  The repeat sent.
     * @param  RepeatedEvents  $made  The events the API made.
     */
    public static function repeated(RepeatEventRequest $repeat, RepeatedEvents $made): string
    {
        $count = count($made->items);
        $endless = ! is_int($repeat->recurrence->count) && ! is_string($repeat->recurrence->until);

        return $endless ? 'The event now repeats.' : 'Created '.($count === 1 ? '1 event' : $count.' events').'.';
    }

    /**
     * A refusal of the repeat, a sentence that names no field drawn on Repeat, where the form draws it; a
     * double booking, which the form draws at the place, as it came.
     *
     * @param  Refusal  $refusal  The API's refusal of repeatEvent.
     */
    public static function onRepeat(Refusal $refusal): Refusal
    {
        $error = $refusal->error;
        if ($error->fields !== [] || $error->code === RefusalCode::AreaClash->value) {
            return $refusal;
        }

        return self::withFields($refusal, [EventInput::REPEAT => $error->message]);
    }

    /**
     * A refusal of the times, its words on the range drawn at the times, since the range chosen is the facts'
     * too and they were not refused.
     *
     * @param  Refusal  $refusal  The API's refusal of setEventMeetings.
     */
    private static function onTheTimes(Refusal $refusal): Refusal
    {
        $fields = [];
        foreach ($refusal->error->fields as $field => $words) {
            $fields[$field === EventInput::RANGE ? 'meetings' : $field] = $words;
        }

        return self::withFields($refusal, $fields);
    }

    /**
     * A refusal of the links, where it refuses a range of the run because the person may not set the links
     * of every event of it, drawn at the choice of events in the server's words, since This event may still
     * be theirs to set; any other as it came, its fields named as the form names them.
     *
     * @param  Refusal  $refusal  The API's refusal of setEventLinks.
     * @param  SetEventLinksRequest  $sent  What was sent.
     */
    private static function linksOnTheRange(Refusal $refusal, SetEventLinksRequest $sent): Refusal
    {
        $error = $refusal->error;
        if ($error->code !== RefusalCode::PermissionMissing->value || ! $sent->range instanceof EventRange || $error->fields !== []) {
            return $refusal;
        }

        return self::withFields($refusal, [EventInput::RANGE => $error->message]);
    }

    /**
     * The same refusal with its fields put in place of its own.
     *
     * @param  Refusal  $refusal  The refusal.
     * @param  array<string, string>  $fields  The fields at fault, as the form names them.
     */
    private static function withFields(Refusal $refusal, array $fields): Refusal
    {
        $error = $refusal->error;

        return new Refusal(new RefusalError($error->code, $error->message, $error->devMessage, $fields, $error->permission, $error->audience, $error->certifications,
            $error->checkIn, $error->heldUp, $error->changeRequest, $error->seatFree, $error->reason, $error->total, $error->registrations, $error->blockedUntil, $error->opensAt));
    }

    /**
     * Whether the form sends a change of a group the person is known not to be allowed to make
     * ({@see EventFieldsOpen}, {@see CurrentPerson::knownNotPermitted()}): the times, the repeat, the event's
     * own fields, its access or its picture without `changeEvent`, a general event's tax class without
     * `setEventTaxClass` too, or a class's pay without `setEventPayArrangement`. Each group is drawn disabled
     * for such a person, so a browser sends none of it; one that arrives anyway, sent by hand or from a page
     * drawn before the person's role changed, is answered as its disabled control would be, before anything
     * is sent, so no part of what was typed is left out without a word. Where nothing is known, each group is
     * read as {@see EventFieldsOpen} says, and the server answers what is sent. The links, whose permission
     * the event's answer gives, are judged where they are read ({@see linksToSet()}).
     *
     * @param  Request  $request  The form's request.
     * @param  EventInput  $input  The form's fields.
     * @param  EventPictureInput  $picture  The picture part.
     */
    private function postedWithoutPermission(Request $request, EventInput $input, EventPictureInput $picture): bool
    {
        if ($this->open->ownKnownNotPermitted()) {
            $ownSent = $request->request->has('note') || $request->request->has('title');
            if (($input->timesDrawn() && ($input->meetingsChanged() || $input->repeats()))
                || ($input->isGeneral() && $picture->toSend())
                || $this->accessToSet($request) !== null
                || ($ownSent && $input->toChange() !== null)
                || ($input->isGeneral() && $this->taxClasses->toSetOnChange($request) !== [])) {
                return true;
            }
        }
        if ($input->isGeneral() && $this->taxClasses->knownNotPermitted() && $this->taxClasses->toSetOnChange($request) !== []) {
            return true;
        }

        return PayArrangementInput::sent($request) && $this->open->payKnownNotPermitted() && $input->drawnForAClass() && PayArrangementInput::from($request, true)->changed();
    }

    /**
     * What a registration lets its holder into, to send among the facts: the Access group read whole where
     * the form drew it, people register for the event here as the form sent it, and what was sent differs
     * from what the form drew.
     *
     * @param  Request  $request  The form's request.
     * @return EventAccessInput|Refusal|null Malformed, on its field, for a window or a door's time that cannot
     *                                       be sent; null where there is nothing to send.
     */
    private function accessToSet(Request $request): EventAccessInput|Refusal|null
    {
        $registration = FormInput::text($request, 'registration');
        $drawnRegistration = FormInput::group($request, EventInput::DRAWN)['registration'] ?? null;
        if (! EventAccessFields::drawn($request)
            || ($registration !== '' ? $registration : $drawnRegistration) !== EventRegistration::Here->value) {
            return null;
        }
        $read = EventAccessFields::read($request, EventAccessFields::GROUP.'.');
        if ($read instanceof Refusal) {
            return $read;
        }
        $drawn = FormInput::group($request, EventAccessFields::GROUP)[EventAccessFields::DRAWN] ?? null;

        return is_string($drawn) && $drawn === EventAccessFields::signature($read) ? null : EventAccessFields::toInput($read);
    }

    /**
     * The links to send, whole ({@see EventLinksInput::toSet()}), with the range the form's choice names,
     * where the links are open to the person: the event is read again for its answer of whether they may set
     * them ({@see EventFieldsOpen::links()}), only where a list that differs was sent. Where the answer says
     * they may not, the group was drawn disabled, and a list sent anyway is answered as its disabled controls
     * would be, before anything is sent.
     *
     * @param  Request  $request  The form's request.
     * @param  EventInput  $input  The form's other fields, the range chosen among them.
     * @param  string  $eventId  The event's id.
     * @return SetEventLinksRequest|Refusal|false|null Malformed, on its field, for a range that cannot be sent;
     *                                                 false where the event's answer says the person may not set
     *                                                 the links; null where there is nothing to send.
     */
    private function linksToSet(Request $request, EventInput $input, string $eventId): SetEventLinksRequest|Refusal|false|null
    {
        $rows = EventLinksInput::toSet($request);
        if ($rows === null) {
            return null;
        }
        $event = $this->api->readEvent($eventId);
        if (! $event instanceof CalendarEvent || $event->state === EventState::Canceled) {
            return null;
        }
        if (! EventFieldsOpen::links($event)) {
            return false;
        }
        $range = $input->range();

        return $range instanceof Refusal ? $range : EventLinksInput::toRequest($rows, $range);
    }

    /**
     * How the instructors of a class are paid, to send: the group Instructor pay where the form drew it, the
     * person may set it, the event was a class as it was read and is not made a general event by the save,
     * This event is the range chosen or no range is asked, and what was sent differs from what the form drew.
     * From the course ticked clears the class's own; otherwise the fields are set. A general event's picture
     * goes after its other calls, and the pay's answer carries no tag, so the pay and the picture never go
     * in one save.
     *
     * @param  Request  $request  The form's request.
     * @param  EventInput  $input  The form's other fields.
     * @param  bool  $general  Whether the save sends the event's fields as a general event's, its picture among them.
     * @return PayArrangementInput|Refusal|null Malformed, on its field, for an amount or a percent that cannot
     *                                          be sent; null where there is nothing to send.
     */
    private function payToSet(Request $request, EventInput $input, bool $general): PayArrangementInput|Refusal|null
    {
        $range = $input->range();
        if (! PayArrangementInput::sent($request) || ! $this->open->pay()
            || ! $input->drawnForAClass() || $general
            || ($range instanceof EventRange && $range !== EventRange::ThisEvent)) {
            return null;
        }
        $pay = PayArrangementInput::from($request, true);
        if (! $pay->changed()) {
            return null;
        }

        return $pay->unsendable() ?? $pay;
    }

    /**
     * Where what was typed cannot be sent: back to the form with what was typed, nothing sent; a picture
     * chosen is asked for again.
     *
     * @param  Request  $request  The form's request.
     * @param  Refusal  $refused  The refusal, `malformed` on its field.
     * @param  string  $operation  The operation it would have gone to.
     * @param  string  $form  The form's page.
     * @param  ?EventPictureInput  $picture  The picture of a general event; null for a class.
     */
    private function unsendable(Request $request, Refusal $refused, string $operation, string $form, ?EventPictureInput $picture): RedirectResponse
    {
        $back = $this->outcome->refused($request, $refused, $operation, self::FORM, $form);
        $picture?->chooseAgain($this->feedback, self::FORM);

        return $back;
    }

    /**
     * Where the times, the facts, the access, the links, the pay or the repeat are refused: back to the form,
     * with the line that the other changes were saved where an earlier call saved
     * ({@see SeveralCallSave::refusedAfterSaving()}), and otherwise with what was typed; a picture chosen is
     * asked for again.
     *
     * @param  Request  $request  The form's request.
     * @param  SeveralCallSave  $save  The calls made so far.
     * @param  Refusal  $refused  The refusal.
     * @param  string  $operation  The operation refused.
     * @param  string  $form  The form's page.
     * @param  ?EventPictureInput  $picture  The picture of a general event; null for a class, and once the picture was sent.
     * @param  ?string  $timesSaved  Where the times and location were saved before it, what the form then says
     *                               of them ({@see keepTimesSaved()}); null where they were not.
     */
    private function refusedLater(Request $request, SeveralCallSave $save, Refusal $refused, string $operation, string $form, ?EventPictureInput $picture, ?string $timesSaved): RedirectResponse
    {
        $this->keepTimesSaved($timesSaved);
        $back = $save->refusedAfterSaving($request, $this->outcome, $this->refusals->forPerson($refused, $operation), self::FORM, $form)
            ?? $this->outcome->refused($request, $refused, $operation, self::FORM, $form);
        $picture?->chooseAgain($this->feedback, self::FORM);

        return $back;
    }

    /**
     * Keep, for the form's next drawing, that its times and location were saved, so that they are drawn as
     * the event now holds them and not as typed, which a second press would send again, and the words the
     * form then says of them above the refusal.
     *
     * @param  ?string  $timesSaved  What the form says of the times saved; null where they were not saved.
     */
    private function keepTimesSaved(?string $timesSaved): void
    {
        if ($timesSaved !== null) {
            $this->feedback->keep(self::TIMES_SAVED, ['saved' => '1', 'words' => $timesSaved]);
        }
    }

    /**
     * What a call of the pay answers the save: its refusal, its fields put on the group's; or, where it was
     * saved, the tag it was sent with, since its answer carries no tag of the event. Only the repeat, which
     * takes no tag, follows it.
     *
     * @param  EventPayArrangement|Refusal  $answer  The API's answer.
     * @param  string  $sent  The tag the call was sent with.
     */
    private static function payTagOf(EventPayArrangement|Refusal $answer, string $sent): Refusal|string
    {
        return $answer instanceof Refusal ? PayArrangementInput::onItsFields($answer) : $sent;
    }

    /**
     * The version tag an answer carries, or its refusal.
     *
     * @param  CalendarEvent|Refusal  $answer  The API's answer.
     */
    private static function tagOf(CalendarEvent|Refusal $answer): Refusal|string
    {
        return $answer instanceof Refusal ? $answer : $answer->etag;
    }
}
