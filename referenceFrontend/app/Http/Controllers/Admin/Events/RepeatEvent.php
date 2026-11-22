<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/events/{eventId}/repeats`: repeat an event as one act (repeatEvent, docs/design.md
 * EVT-15), from the repeat form's Save, its choice sent as a recurrence ({@see EventInput::toRepeat()}).
 * Each repeat is an event of its own, in the state of the one repeated, at the same time of day where the
 * organization is; one area another event holds then makes none of them, and the server's words name
 * that event. The page then says how many events were created, or, for a repeat that never ends, that
 * the event now repeats. The idempotency key the form drew makes a second press make one set.
 */
final readonly class RepeatEvent
{
    /** The form's name on its page. */
    public const string FORM = 'repeat';

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  Handed to the form's reader.
     * @param  UrlGenerator  $urls  The event's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Make the repeats.
     *
     * @param  Request  $request  The repeat form.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        // The event is read only for a weekly or monthly choice, whose days are its first meeting's.
        $event = null;
        $repeat = (new EventInput($request, $this->time))->toRepeat(function () use ($eventId, &$event): ?\DateTimeInterface {
            $event = $this->api->readEvent($eventId);

            return $event instanceof Refusal ? null : ($event->meetings[0]->startsAt ?? null);
        });
        if ($event instanceof Refusal) {
            $repeat = $event;
        }
        $made = $repeat instanceof Refusal ? $repeat : $this->api->repeatEvent($eventId, $repeat, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'repeatEvent', self::FORM, $this->urls->route('admin.events.repeat', ['eventId' => $eventId]));
        }
        $count = count($made->items);
        $endless = ! is_int($repeat->recurrence->count) && ! is_string($repeat->recurrence->until);

        return $this->outcome->done($request, $this->urls->route('admin.events.show', ['eventId' => $eventId]),
            $endless ? 'The event now repeats.' : 'Created '.($count === 1 ? '1 event' : $count.' events').'.');
    }
}
