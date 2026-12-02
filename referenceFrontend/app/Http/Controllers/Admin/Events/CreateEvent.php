<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RepeatEventRequest;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Events\EventWords;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/events`: make an event (createEvent, docs/design.md W-39, W-54), a draft or a private one,
 * from the form as {@see EventInput} reads it, and go on to its page, where what the server filled from
 * the course or from the event it started from is shown. A refusal, an area another event holds then
 * among them, comes back to the page it was sent from (New event, Duplicate, Book an area or Schedule a
 * class) in the server's words, at its field where it names one, with what was typed, and no picture is
 * sent. The form carries the idempotency key its page drew, so a second press, or a press again after an answer whose outcome is not
 * known, makes no second event (API-4).
 *
 * A picture chosen on the form (EVT-42, {@see EventPictureInput}) is set once the event is made, for a
 * general event alone: a class's picture is its course's, so none is sent for a class. Where it
 * is refused the event stands, so the browser still goes on to its page, which says in a notice that
 * stays that its picture was not saved, in the server's words.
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
final readonly class CreateEvent
{
    /** The form's name on its page. */
    public const string FORM = 'event';

    /** The field of the idempotency key the repeat is sent with, apart from the event's own. */
    public const string REPEAT_KEY = 'repeatIdempotencyKey';

    /** What the event's page says above its sections where the new event's repeat was refused. */
    public const string NOT_REPEATED = 'The event was created. It does not repeat yet.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  Reads the times typed.
     * @param  UrlGenerator  $urls  The event's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  What the event's page says of a picture refused.
     * @param  RefusalsForPeople  $refusals  A refusal of the picture as a person reads it.
     * @param  FileUploads  $uploads  The one reader of the picture chosen.
     * @param  EventTaxClasses  $taxClasses  The tax class of the new event's own lines.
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
        $event = $input->toCreate();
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
        $notSaved = false;
        foreach ($general ? $this->taxClasses->toSetOnNew($made->id, $request) : [] as $chosen) {
            $classed = $this->api->setEventTaxClass($made->id, $chosen['line'], $chosen['body'], $etag);
            if ($classed instanceof Refusal) {
                $this->feedback->keep(EventTaxClasses::NOT_SAVED, ['words' => $this->taxClasses->refusedOnNew($classed)]);
                $notSaved = true;

                break;
            }
            $etag = $classed->etag;
        }
        $sent = $general ? $picture->sendPicture($made->id, $etag, $this->api, $this->refusals) : null;
        if ($sent instanceof ShownRefusal) {
            $this->feedback->keep(EventPictureInput::NOT_SAVED, ['words' => EventWords::pictureNotSaved($sent->message)]);
        }
        $repeated = null;
        if ($repeat instanceof RepeatEventRequest) {
            $repeatKey = FormInput::text($request, self::REPEAT_KEY);
            $repeats = $this->api->repeatEvent($made->id, $repeat, $repeatKey);
            if ($repeats instanceof Refusal) {
                $this->feedback->keep(ChangeEvent::TIMES_SAVED, ['words' => self::NOT_REPEATED]);
                // The event's page sends the repeat again with the key it was sent with, where its outcome is not known.
                $request->replace([...$request->only([EventInput::REPEAT, EventInput::REPEAT_ENDS, EventInput::MONTHLY, 'recurrence']), IdempotencyKeys::FIELD => $repeatKey]);

                return $this->outcome->refused($request, ChangeEvent::onRepeat($repeats), 'repeatEvent', ChangeEvent::FORM, $this->urls->route('admin.events.show', ['eventId' => $made->id]));
            }
            $repeated = ChangeEvent::repeated($repeat, $repeats);
        }
        if ($notSaved || $sent instanceof ShownRefusal) {
            if ($repeated !== null) {
                $this->feedback->done($repeated);
            }

            return new RedirectResponse($page, 303);
        }

        return $this->outcome->done($request, $page, 'The event was created.'.($repeated === null ? '' : ' '.$repeated));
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
            $picture->chooseAgain($this->feedback, self::FORM);
        }

        return $back;
    }
}
