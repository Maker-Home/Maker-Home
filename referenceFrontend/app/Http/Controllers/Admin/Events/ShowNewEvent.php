<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Events\EventChoices;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/new`: the form that makes an event (createEvent, docs/design.md W-39 steps 1 and
 * 2, W-54): a class of a course or a general event, its title, its categories as boxes that can each be
 * ticked, who it is for, how a person comes, its place, its first meeting, its prices and seats, and
 * whether it asks the waiver. It opens in a modal over the list, and is a page of its own with script
 * off.
 *
 * Picking a course fills nothing here: what is left empty is sent as no value, and the server fills it
 * from the course. `?course=` chooses a course, as Schedule a class on a course's page does. `?from=` starts the form from a previous event, which the server fills what is left
 * empty from (decision 24 of the events plan); the form then names that event and chooses nothing for
 * the person. `?hold=1` is Book an area: the same form, with private chosen and an area as its place, for a
 * private use of an area that holds it and that only admins see (decision 25). The areas, categories and
 * courses offered are those the API answers now. The form carries an idempotency key, so a second press
 * makes no second event.
 */
final readonly class ShowNewEvent
{
    /**
     * @param  ApiClient  $api  The API, which names the event it starts from.
     * @param  EventChoices  $choices  The areas, categories and courses to choose from.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private EventChoices $choices,
        private AdminAnswers $answers,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The form.
     *
     * @param  Request  $request  The request, with `from`, `hold` or `course` in its query.
     */
    public function __invoke(Request $request): Response
    {
        $fromId = FormInput::query($request, 'from');
        $from = null;
        if ($fromId !== null) {
            $from = $this->api->readManagedEvent($fromId);
            if ($from instanceof Refusal) {
                return $this->answers->refusedPage($from, 'readManagedEvent', 'New event');
            }
        }
        $hold = $from === null && FormInput::query($request, 'hold') === '1';

        return new Response($this->views->make('admin.events.new', [
            'from' => $from,
            'course' => $from === null ? FormInput::query($request, 'course') : null,
            'hold' => $hold,
            'areas' => $this->choices->areas(),
            'categories' => $this->choices->categories(),
            'courses' => $this->choices->courses(),
            'idempotencyKey' => $this->keys->forForm($request, CreateEvent::FORM),
        ])->render());
    }
}
