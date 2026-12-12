<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEvent;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RespondsWith;
use App\Support\Kit\Combobox;
use App\Support\Search\TypedWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/{eventId}/instructors/new`, and the same by POST: Add an instructor to an event with
 * no course (docs/design.md EVT-11), from its Instructors card: a search of the roll by the words of a name
 * or an email address (listPeople), ten at a time by its own cursor, only once enough is typed. Each person
 * found has Add, a button of the one form that names them as an instructor ({@see AddEventInstructor}). Its
 * box is the kit's combobox, which asks this page by POST as a person types and reads its rows; with script
 * off it is a GET form, and each search is a page of its own. The event is read with the search
 * (readEvent), so the rows carry the version tag of the read that drew them ({@see RecordTags}), and each
 * row's Add says what it would change. For an event of a run, the form first asks which events take the
 * person (EVT-15), which the page draws above the box when it opens, so the choice stands while the person
 * types.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class FindEventInstructor
{
    /** The page's title. */
    public const string TITLE = 'Add an instructor';

    /** The query's name of the search's cursor. */
    public const string CURSOR = 'cursor';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  RefusalsForPeople  $refusals  A refused search as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words and the cursor in its query, or the words in its body for a POST.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): Response
    {
        $this->access->token();
        $words = TypedWords::sent($request);
        $read = $this->pool->readEvent($eventId);
        $found = $words->askable() ? $this->pool->listPeople($words->text, cursor: FormInput::query($request, self::CURSOR), limit: Combobox::ROWS, returnTotalSize: true)->answer() : null;
        $refusal = $found instanceof Refusal ? $this->refusals->forPerson($found, 'listPeople') : null;
        $event = $read->answer();

        return new Response($this->views->make('admin.events.findInstructor', [
            'eventId' => $eventId,
            'words' => $words->text,
            'found' => $found instanceof Refusal ? null : $found,
            'refusal' => $refusal,
            'etag' => $event instanceof CalendarEvent ? $event->etag : null,
            'ranges' => $event instanceof CalendarEvent && $event->ranges?->thisAndFollowing !== null ? $event->ranges : null,
        ])->render(), $refusal === null ? 200 : AdminResponses::statusOf($refusal));
    }
}
