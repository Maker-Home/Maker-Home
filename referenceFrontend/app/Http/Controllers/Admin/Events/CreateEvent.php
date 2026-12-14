<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RepeatEventRequest;
use App\ApiClient\SetEventInstructorsRequest;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Events\EventWords;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use App\Support\Events\EventLinkRows;
use App\Support\Kit\FileUploads;
use App\Support\Kit\Pills;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * `POST /admin/events`: make an event (createEvent, docs/design.md W-39, W-54), a draft or a private one,
 * from the form as {@see EventInput} reads it, and go on to its page, where what the server filled from
 * the course or from the event it started from is shown. A refusal, an area another event holds then
 * among them, comes back to the page it was sent from (New event, Duplicate, Book an area or Schedule a
 * class) in the server's words, at its field where it names one, with what was typed, and no picture is
 * sent. The form carries the idempotency key its page drew, so a second press, or a press again after an answer whose outcome is not
 * known, makes no second event (API-4).
 *
 * A picture chosen on the form (EVT-1, {@see EventPictureInput}) is set once the event is made, for a
 * general event alone: a class's picture is its course's, so none is sent for a class. Where it
 * is refused the event stands, so the browser still goes on to its page, which says in a notice that
 * stays that its picture was not saved, in the server's words.
 *
 * What a registration lets its holder into is sent with the event where the Access group differs from what
 * the page drew ({@see ChangeEvent::accessToSet()}), and so are a general event's Store items. Once it is
 * made, its links are set (setEventLinks) where any was typed, then who teaches it (setEventInstructors)
 * where any was named, each with the version tag the call before answered. A refusal of either leaves the
 * event made: the rest is sent, and the browser goes on to the event's page, which shows the refusal above
 * its sections as it shows a refusal of its Save, the links typed drawn again for another Save, and the
 * people picked to teach it named on its card Instructors as not added, to add there. With script off, Show
 * the course's instructors ({@see SHOW_COURSE}) saves nothing and draws the page again for the course chosen,
 * with what was typed.
 *
 * Before the picture, for a general event, the tax class of its seat and of its materials fee chosen on the
 * form apart from the class of its type is set ({@see EventTaxClasses::toSetOnNew()}), the seat first,
 * the first with the version tag the creation answered and each after with the tag the line before answered, where the form drew the fields and sent them.
 * A class chosen by a person known not to be allowed to set it, which the form draws disabled, is answered before
 * anything is sent, as its disabled select would be ({@see FormOutcome::notPermitted()}).
 * Where a class is refused, a reauthentication asked among them, the event stands: the picture is still
 * sent, and the browser goes on to the event's page, which says in a notice that stays that its tax classes
 * were not saved, in the server's words, beside the picture's own notice where it too was refused. The
 * picture goes with the event's version tag the creation answered, or, where a line's class was set, the tag
 * the last line's write answered.
 *
 * Where the form's Repeat chose a rule, the event is repeated last (repeatEvent, EVT-15), once its tax
 * classes and picture are set, so its repeats take them, with the form's second idempotency key
 * ({@see REPEAT_KEY}). A rule that cannot be sent is refused with the rest of the form, before anything is
 * made. Where the repeat alone is refused, the event stands: the browser goes to its page, which draws its
 * times as created, the rule as sent and the refusal on Repeat, under the notice that the event was created
 * and does not repeat yet ({@see ChangeEvent::TIMES_SAVED}), and whose Save sends the repeat alone with the
 * key it was sent with. Only the rule and that key are kept for it: the rest of the form is drawn from the
 * event as the server made it.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class CreateEvent
{
    /** The form's name on its page. */
    public const string FORM = 'event';

    /** The field of the idempotency key the repeat is sent with, apart from the event's own. */
    public const string REPEAT_KEY = 'repeatIdempotencyKey';

    /** The button that, with script off, draws the page again for the course chosen, saving nothing. */
    public const string SHOW_COURSE = 'showCourse';

    /** The line of pills that names who teaches it, each pill sending a person's id. */
    public const string INSTRUCTORS = 'instructorIds';

    /** What the event's page says above its sections where the new event's repeat was refused. */
    public const string NOT_REPEATED = 'The event was created. It does not repeat yet.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  Reads the times typed.
     * @param  UrlGenerator  $urls  The event's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  RefusalsForPeople  $refusals  A refusal of the picture as a person reads it.
     * @param  FileUploads  $uploads  The one reader of the picture chosen.
     * @param  EventTaxClasses  $taxClasses  The tax class of the new event's own lines.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private RefusalsForPeople $refusals,
        private FileUploads $uploads,
        private EventTaxClasses $taxClasses,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $from = FormInput::filled($request, 'fromEventId');
        $course = FormInput::filled($request, 'course');
        $backTo = $this->urls->route('admin.events.new', match (true) {
            $from !== null => ['from' => $from],
            FormInput::text($request, 'hold') === '1' => ['hold' => '1'],
            $course !== null => ['course' => $course],
            default => [],
        });
        // A press of Add or Remove of a pricing level with script off draws the form again, saving nothing.
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        // Show the course's instructors with script off draws the form again for the course chosen, saving nothing.
        if ($request->request->has(self::SHOW_COURSE)) {
            return $this->outcome->shownAgain($request, self::FORM, $backTo, Arr::except($request->request->all(), ['_token', self::SHOW_COURSE]));
        }
        $input = new EventInput($request, $this->time);
        $picture = EventPictureInput::of($request, false, $this->uploads);
        $general = $input->isGeneral();
        if ($general && $this->taxClasses->knownNotPermitted() && $this->taxClasses->choseApart($request)) {
            return $this->outcome->notPermitted($request, self::FORM, $backTo);
        }
        $early = $general ? $picture->refusedBeforeSending() : null;
        if ($early !== null) {
            return $this->outcome->refused($request, $early, 'createEvent', self::FORM, $backTo);
        }
        $access = ChangeEvent::accessToSet($request);
        $event = $access instanceof Refusal ? $access : $input->toCreate($access ?? Omitted::Field);
        $repeat = $input->repeats() ? $input->toRepeat($input->firstStart()) : null;
        if ($event instanceof Refusal) {
            return $this->refused($request, EventInput::together($event, $repeat instanceof Refusal ? $repeat : null), $picture, $general, $backTo);
        }
        if ($repeat instanceof Refusal) {
            return $this->refused($request, $repeat, $picture, $general, $backTo);
        }
        $made = $this->api->createEvent($event, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->refused($request, $made, $picture, $general, $backTo);
        }
        $page = $this->urls->route('admin.events.show', ['eventId' => $made->id]);
        $etag = $made->etag;
        // The links and who teaches it, each its own call on the event just made; a refusal of either is kept,
        // and shown on the event's page once the rest is sent, with what was typed for it.
        $later = null;
        $links = EventLinksInput::toSet($request);
        if ($links !== null && $links !== []) {
            $set = $this->api->setEventLinks($made->id, EventLinksInput::toRequest($links, Omitted::Field), $etag);
            if ($set instanceof Refusal) {
                $later = ['refusal' => $set, 'operation' => 'setEventLinks', 'kept' => [EventLinksInput::DRAWN, EventLinkRows::FIELD]];
            } else {
                $etag = $set->etag;
            }
        }
        $instructors = self::instructors($request);
        if ($instructors !== []) {
            $set = $this->api->setEventInstructors($made->id, new SetEventInstructorsRequest($instructors), $etag);
            if ($set instanceof Refusal) {
                // The people picked are kept by name, so the event's page says who was not added.
                $later ??= ['refusal' => $set, 'operation' => 'setEventInstructors', 'kept' => []];
                $later['kept'] = [...$later['kept'], self::INSTRUCTORS, Pills::NAMES];
            } else {
                $etag = $set->etag;
            }
        }
        foreach ($general ? $this->taxClasses->toSetOnNew($made->id, $request) : [] as $chosen) {
            $classed = $this->api->setEventTaxClass($made->id, $chosen['line'], $chosen['body'], $etag);
            if ($classed instanceof Refusal) {
                $this->outcome->keep(EventTaxClasses::NOT_SAVED, ['words' => $this->taxClasses->refusedOnNew($classed)]);
                break;
            }
            $etag = $classed->etag;
        }
        $sent = $general ? $picture->sendPicture($made->id, $etag, $this->api, $this->refusals) : null;
        if ($sent instanceof ShownRefusal) {
            $this->outcome->keep(EventPictureInput::NOT_SAVED, ['words' => EventWords::pictureNotSaved($sent->message)]);
        }
        if ($repeat instanceof RepeatEventRequest) {
            $repeatKey = FormInput::text($request, self::REPEAT_KEY);
            $repeats = $this->api->repeatEvent($made->id, $repeat, $repeatKey);
            if ($repeats instanceof Refusal) {
                $this->outcome->keep(ChangeEvent::TIMES_SAVED, ['words' => self::NOT_REPEATED]);
                // The event's page sends the repeat again with the key it was sent with, where its outcome is not known.
                $request->replace([...$request->only([EventInput::REPEAT, EventInput::REPEAT_ENDS, EventInput::MONTHLY, 'recurrence', ...($later['kept'] ?? [])]), IdempotencyKeys::FIELD => $repeatKey]);

                return $this->outcome->refused($request, ChangeEvent::onRepeat($repeats), 'repeatEvent', ChangeEvent::FORM, $this->urls->route('admin.events.show', ['eventId' => $made->id]));
            }
        }

        if ($later !== null) {
            // The event stands: its page shows the refusal as it shows one of its Save, with the links typed kept.
            $request->replace($request->only($later['kept']));

            return $this->outcome->refused($request, $later['refusal'], $later['operation'], ChangeEvent::FORM, $page);
        }

        return $this->outcome->to($page);
    }

    /**
     * The people named to teach it, each once, in the order of their pills; none where the line was not sent.
     *
     * @param  Request  $request  The form's request.
     * @return list<string>
     */
    private static function instructors(Request $request): array
    {
        return array_values(array_unique(FormInput::values($request, self::INSTRUCTORS)));
    }

    /**
     * Back to the form with the refusal of the event, and, for a general event, the picture asked for again.
     *
     * @param  Request  $request  The form's request.
     * @param  Refusal  $refusal  The refusal, the form's own or the API's.
     * @param  EventPictureInput  $picture  The picture chosen.
     * @param  bool  $general  Whether the event is a general one, which alone takes a picture.
     * @param  string  $backTo  The form's page.
     */
    private function refused(Request $request, Refusal $refusal, EventPictureInput $picture, bool $general, string $backTo): RedirectResponse
    {
        $back = $this->outcome->refused($request, $refusal, 'createEvent', self::FORM, $backTo);
        if ($general) {
            $picture->chooseAgain($this->outcome, self::FORM);
        }

        return $back;
    }
}
