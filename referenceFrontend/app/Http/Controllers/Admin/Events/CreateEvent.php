<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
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
 * among them, comes back to the form in the server's words, and no picture is sent. The form carries the
 * idempotency key its page drew, so a second press, or a press again after an answer whose outcome is not
 * known, makes no second event (API-4).
 *
 * A picture chosen on the form (EVT-42, {@see EventPictureInput}) is set once the event is made, for a
 * general event alone: a class's picture is its course's, so none is sent for a class. Where it
 * is refused the event stands, so the browser still goes on to its page, which says in a notice that
 * stays that its picture was not saved, in the server's words.
 *
 * Before the picture, for a general event, the tax class of its seat and of its materials fee chosen on the
 * form apart from the class of its type is set ({@see EventTaxClasses::toSetOnNew()}), the seat first,
 * the first with the version tag the creation answered and each after with the tag the line before answered, where the form drew the fields and the person may set them.
 * Where a class is refused, a reauthentication asked among them, the event stands: the picture is still
 * sent, and the browser goes on to the event's page, which says in a notice that stays that its tax classes
 * were not saved, in the server's words, beside the picture's own notice where it too was refused. The
 * picture goes with the event's version tag the creation answered, or, where a line's class was set, the tag
 * the last line's write answered.
 */
final readonly class CreateEvent
{
    /** The form's name on its page. */
    public const string FORM = 'event';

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
        $backTo = $this->urls->route('admin.events.new', $from === null ? (FormInput::text($request, 'hold') === '1' ? ['hold' => '1'] : []) : ['from' => $from]);
        $input = new EventInput($request, $this->time);
        $picture = EventPictureInput::of($request, false, $this->uploads);
        $general = $input->isGeneral();
        $early = $general ? $picture->refusedBeforeSending() : null;
        if ($early !== null) {
            return $this->outcome->refused($request, $early, 'createEvent', self::FORM, $backTo);
        }
        $event = $input->toCreate();
        if ($event instanceof Refusal) {
            return $this->refused($request, $event, $picture, $general, $backTo);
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
        if ($notSaved || $sent instanceof ShownRefusal) {
            return new RedirectResponse($page, 303);
        }

        return $this->outcome->done($request, $page, 'The event was created.');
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
