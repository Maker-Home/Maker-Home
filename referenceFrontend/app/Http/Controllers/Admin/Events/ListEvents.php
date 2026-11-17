<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\EventCategoryHeadingList;
use App\ApiClient\EventState;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/events`: every event, drafts and private ones among them, by its first meeting, a page at
 * a time (listManagedEvents, docs/design.md ADM-1, W-39, W-54), filtered by plain choices that are links:
 * where an event stands, and one category. A list kept to some days, as the admin's home opens it for
 * today's classes, takes them from its address as `from` and `until`, each a day, and keeps to them; a
 * day that is not one is let go. Each event shows its state as the API answers it, when it
 * first meets, where, who it is for, how a person comes and, for an event of a run, the day its run ends.
 * The categories offered as filters are those listEventCategories answers now. New event and Book an area
 * are offered where the API says the person may manage events; Book an area is the same form opened with
 * private chosen.
 */
final readonly class ListEvents
{
    /** The categories offered as filters at most: the largest page the API gives. */
    private const int CATEGORIES = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  CurrentPerson  $person  What the person may do.
     * @param  RefusalsForPeople  $refusals  Makes the categories' refusal fit to show.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $state = EventState::tryFrom(FormInput::query($request, 'state') ?? '');
        $categoryId = FormInput::query($request, 'categoryId');
        if ($categoryId !== null && preg_match('/^[A-Za-z0-9]{22,64}$/', $categoryId) !== 1) {
            $categoryId = null;
        }
        $from = self::day(FormInput::query($request, 'from'));
        $until = self::day(FormInput::query($request, 'until'));
        $events = $this->api->listManagedEvents(state: $state, from: $from, until: $until, categoryId: $categoryId, cursor: FormInput::query($request, 'cursor'));
        if ($events instanceof Refusal) {
            return $this->answers->refusedPage($events, 'listManagedEvents', 'Events');
        }
        $categories = $this->api->listEventCategories(limit: self::CATEGORIES);

        return new Response($this->views->make('admin.events.index', [
            'events' => $events,
            'state' => $state,
            'categoryId' => $categoryId,
            'from' => $from,
            'until' => $until,
            'categories' => $categories instanceof EventCategoryHeadingList ? $categories->items : [],
            'categoriesRefusal' => $categories instanceof Refusal ? $this->refusals->forPerson($categories, 'listEventCategories') : null,
            'mayManage' => $this->person->holds(PermissionKey::EventsEventManage),
        ])->render());
    }

    /**
     * A day from the address, or null where it is not one.
     *
     * @param  ?string  $value  The value sent.
     */
    private static function day(?string $value): ?string
    {
        if ($value === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $day !== false && $day->format('Y-m-d') === $value ? $value : null;
    }
}
