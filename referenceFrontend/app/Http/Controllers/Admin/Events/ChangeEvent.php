<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\EventRange;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/events/{eventId}`: change an event's facts (changeEvent, docs/design.md W-39 step 5),
 * sending only what was typed otherwise than the form was drawn with ({@see EventInput}); a form sent
 * with nothing changed calls nothing. A refusal, a published event made private or a canceled one among
 * them, comes back to the form in the server's words, with what was typed, and no picture is sent.
 *
 * Its picture (EVT-42, {@see EventPictureInput}) is a general event's alone, since a class's is its
 * course's, so none is sent for a class. It is sent after the facts are saved: a file chosen is set,
 * the tick removes it, and a file that did not arrive, or a file with the tick, is refused before
 * anything is sent. A picture refused once the
 * facts were saved draws the form again from the event as it now stands, with the server's words beside
 * the field and the line that the other changes were saved.
 *
 * For a general event, the tax class of its seat and of its materials fee is set first, before its facts,
 * where the form drew them and the class chosen is not the one the form was drawn with
 * ({@see EventTaxClasses}), with the version tag the form was drawn with ({@see RecordTags}): a class chosen
 * over a version changed since is refused, and so is nothing else saved. A refusal comes back to the form in
 * the server's words beside its field, with what was typed; where the server asks a recent
 * reauthentication, its dialog is drawn over the form, and its one answer sends the form again. The facts go
 * with the tag the form was drawn with, or, where a line's class was set, the tag the last line's write
 * answered; the picture goes with the tag the facts' save answered, or the facts' own tag where none were
 * sent. Nothing is read again for a tag.
 *
 * For an event of a run, the facts go to this event, this and following events, or all events of the run, as
 * the form's choice sent it (EVT-15); where the event is posted, its tax classes and its picture are this
 * event's alone.
 */
final readonly class ChangeEvent
{
    /** The form's name on its page. */
    public const string FORM = 'eventFacts';

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  Gives the organization's currency.
     * @param  UrlGenerator  $urls  The event's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  The refusal of the picture, for the form's page.
     * @param  RefusalsForPeople  $refusals  A refusal of the picture as a person reads it.
     * @param  FileUploads  $uploads  The one reader of the picture chosen.
     * @param  EventTaxClasses  $taxClasses  The tax class of the event's own lines.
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
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $page = $this->urls->route('admin.events.show', ['eventId' => $eventId]);
        $form = $this->urls->route('admin.events.edit', ['eventId' => $eventId]);
        $input = new EventInput($request, $this->time);
        $picture = EventPictureInput::of($request, true, $this->uploads);
        $general = $input->isGeneral();
        $early = $general ? $picture->refusedBeforeSending() : null;
        if ($early !== null) {
            return $this->outcome->refused($request, $early, 'changeEvent', self::FORM, $form);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeEvent', self::FORM, $form);
        }
        $change = $input->toChange();
        if ($change instanceof Refusal) {
            $back = $this->outcome->refused($request, $change, 'changeEvent', self::FORM, $form);
            if ($general) {
                $picture->chooseAgain($this->feedback, self::FORM);
            }

            return $back;
        }
        $set = false;
        foreach ($general ? $this->taxClasses->toSetOnChange($request) : [] as $chosen) {
            $classed = $this->api->setEventTaxClass($eventId, $chosen['line'], $chosen['body'], $etag);
            if ($classed instanceof Refusal) {
                $back = $this->taxClasses->refusedOnForm($request, $classed, $chosen['line'], $eventId, self::FORM, $form);
                $picture->chooseAgain($this->feedback, self::FORM);

                return $back;
            }
            $etag = $classed->etag;
            $set = true;
        }
        if ($change !== null) {
            $changed = $this->api->changeEvent($eventId, $change, $etag);
            if ($changed instanceof Refusal) {
                $back = $this->outcome->refused($request, $changed, 'changeEvent', self::FORM, $form);
                if ($general) {
                    $picture->chooseAgain($this->feedback, self::FORM);
                }

                return $back;
            }
            $etag = $changed->etag;
        }
        $sent = $general ? $picture->sendPicture($eventId, $etag, $this->api, $this->refusals) : null;
        if ($sent instanceof ShownRefusal) {
            $this->feedback->refused($sent, self::FORM);
            if ($change !== null || $set) {
                $this->feedback->keep(EventPictureInput::OTHERS_SAVED, ['saved' => '1']);
            }

            return new RedirectResponse($form, 303);
        }

        $several = $change !== null && in_array($change->range, [EventRange::ThisAndFollowing, EventRange::AllEvents], true);

        return $this->outcome->done($request, $page, match (true) {
            $several => 'The events were changed.',
            $change !== null || $set => 'The event was changed.',
            default => $sent ?? 'Nothing was changed.',
        });
    }
}
