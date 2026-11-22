<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RepeatedEvents;
use App\ApiClient\RepeatEventRequest;
use App\ApiClient\SetEventMeetingsRequest;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/events/{eventId}/meetings`: the event's times, its place and how it repeats, as one form
 * (docs/design.md EVT-15, EVT-8, EVT-25). Each time typed is read where the organization is and sent as a
 * moment in UTC ({@see EventInput}); a time the clocks skip is refused on its field before anything is
 * sent, and so is a rule for an event with no start.
 *
 * Save makes up to two calls. First setEventMeetings, only where a time or the place differs from what
 * the form was drawn with ({@see EventInput::meetingsChanged()}), with the event's version tag the form
 * was drawn with ({@see RecordTags}), the reason for a published event, and for an event of a run the
 * form's choice of which of its events take them, sent as `range`. Then repeatEvent, where a rule is
 * chosen, with the form's idempotency key; an event of a run draws its rule disabled and sends none. So
 * a repeat added to a published event moves nothing and tells nobody.
 *
 * Where the first is refused, a double booking among them, nothing is saved, and the form comes back as
 * sent. Where the second is refused after the first went through, the form comes back with the times as
 * saved, the rule as sent and the refusal on Repeat, under a notice that the times were saved and the
 * event does not repeat yet ({@see SAVED}): its next Save sends the repeat alone, Save anyway too.
 *
 * A press of "+ Add meeting" or a row's Remove sent with script off saves nothing and draws the form again
 * with one row more or one row less ({@see FormOutcome::rowsChanged()}).
 */
final readonly class SetEventMeetings
{
    /** The form's name on its page. */
    public const string FORM = 'eventMeetings';

    /** The name under which the form keeps, for its next drawing, that the times were saved but the repeat was refused. */
    public const string SAVED = 'eventMeetingsSaved';

    /** What the form then says above it. */
    public const string SAVED_WORDS = 'The times and location were saved. The event does not repeat yet.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  Reads the times typed.
     * @param  UrlGenerator  $urls  The event's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  What the form says when the repeat alone was refused.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $form = $this->urls->route('admin.events.meetings', ['eventId' => $eventId]);
        $rows = $this->outcome->rowsChanged($request, self::FORM, $form);
        if ($rows !== null) {
            return $rows;
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setEventMeetings', self::FORM, $form);
        }
        $input = new EventInput($request, $this->time);
        $meetings = $input->meetingsChanged() ? $input->toMeetings() : null;
        $repeat = $input->repeats() ? $input->toRepeat($input->firstStart()) : null;
        if ($meetings instanceof Refusal) {
            return $this->outcome->refused($request, EventInput::together($meetings, $repeat instanceof Refusal ? $repeat : null), 'setEventMeetings', self::FORM, $form);
        }
        if ($repeat instanceof Refusal) {
            return $this->outcome->refused($request, $repeat, 'repeatEvent', self::FORM, $form);
        }
        $done = [];
        if ($meetings instanceof SetEventMeetingsRequest) {
            $set = $this->api->setEventMeetings($eventId, $meetings, $etag);
            if ($set instanceof Refusal) {
                return $this->outcome->refused($request, $set, 'setEventMeetings', self::FORM, $form);
            }
            $done[] = 'The times and the location were saved.';
        }
        if ($repeat instanceof RepeatEventRequest) {
            $made = $this->api->repeatEvent($eventId, $repeat, FormInput::text($request, IdempotencyKeys::FIELD));
            if ($made instanceof Refusal) {
                if ($done !== []) {
                    $this->feedback->keep(self::SAVED, ['words' => self::SAVED_WORDS]);
                }

                return $this->outcome->refused($request, $made, 'repeatEvent', self::FORM, $form);
            }
            $done[] = self::repeated($repeat, $made);
        }

        return $this->outcome->done($request, $this->urls->route('admin.events.show', ['eventId' => $eventId]), $done === [] ? 'Nothing was changed.' : implode(' ', $done));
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
}
