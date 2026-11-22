<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/events/{eventId}/repeats/review`: the step between the repeat form and the repeats
 * (docs/design.md EVT-15): it says, before the press, how many events will be made, how they repeat and
 * in what state each starts, and carries what was chosen on to {@see RepeatEvent} with an idempotency
 * key, so a second press makes one set. It calls nothing that changes anything, and works out no day: the
 * server places each repeat. A choice or a number that cannot be sent goes back to the form, on its
 * field. In a modal the step is drawn in place of the form, as a refused form is.
 */
final readonly class ReviewRepeat
{
    /**
     * @param  ApiClient  $api  The API, which reads the event.
     * @param  OrganizationTime  $time  Handed to the form's reader.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  The step's idempotency key.
     * @param  UrlGenerator  $urls  The form's page.
     * @param  FormOutcome  $outcome  Back to the form.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private AdminAnswers $answers,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private Factory $views,
    ) {}

    /**
     * The step.
     *
     * @param  Request  $request  The repeat form.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): Response|RedirectResponse
    {
        // The event is read here for a monthly choice, whose weekday is its first meeting's, and below for the step.
        $read = null;
        $repeat = (new EventInput($request, $this->time))->toRepeat(function () use ($eventId, &$read): ?\DateTimeInterface {
            $read = $this->api->readEvent($eventId);

            return $read instanceof Refusal ? null : ($read->meetings[0]->startsAt ?? null);
        });
        if ($read instanceof Refusal) {
            return $this->answers->refusedPage($read, 'readEvent', 'Repeat the event');
        }
        if ($repeat instanceof Refusal) {
            return $this->outcome->refused($request, $repeat, 'repeatEvent', RepeatEvent::FORM, $this->urls->route('admin.events.repeat', ['eventId' => $eventId]));
        }
        $unopened = $this->answers->unlessRoleGives(PermissionKey::EventsEventViewAll, 'Repeat the event');
        if ($unopened !== null) {
            return $unopened;
        }
        $event = $read ?? $this->api->readEvent($eventId);
        if ($event instanceof Refusal) {
            return $this->answers->refusedPage($event, 'readEvent', 'Repeat the event');
        }

        return new Response($this->views->make('admin.events.repeatReview', [
            'event' => $event,
            'repeat' => $repeat,
            'idempotencyKey' => $this->keys->forForm($request, RepeatEvent::FORM),
        ])->render());
    }
}
