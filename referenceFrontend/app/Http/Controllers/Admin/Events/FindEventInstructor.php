<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEvent;
use App\ApiClient\PersonList;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/{eventId}/instructors/new`: Add an instructor to an event with no course
 * (docs/design.md EVT-11), from its Instructors card: a search of the roll by the words of a name or an
 * email address (listPeople), ten at a time by its own cursor, only once something is typed. Each person
 * found has Add, a form that names them as an instructor ({@see AddEventInstructor}). Each search is a
 * page of its own: its box is a GET form, which works with script off. Where people are found, the event is
 * read (readEvent), so each Add carries its version tag ({@see RecordTags}). For an event of a run, the
 * people found are one form that first asks which events take the person (EVT-15), with what each choice
 * would change as the read answered it.
 */
final readonly class FindEventInstructor
{
    /** The page's title. */
    public const string TITLE = 'Add an instructor';

    /** The query's name of the words searched for. */
    public const string FIND = 'find';

    /** The query's name of the search's cursor. */
    public const string CURSOR = 'cursor';

    /** How many people a page of the search shows. */
    private const int FEW = 10;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  A refused search as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words and the cursor in its query.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): Response
    {
        $find = FormInput::query($request, self::FIND);
        $found = $find === null ? null : $this->pool->listPeople($find, cursor: FormInput::query($request, self::CURSOR), limit: self::FEW, returnTotalSize: true)->answer();
        $refusal = $found instanceof Refusal ? $this->refusals->forPerson($found, 'listPeople') : null;
        $event = $found instanceof PersonList && $found->items !== [] ? $this->pool->readEvent($eventId)->answer() : null;

        return new Response($this->views->make('admin.events.findInstructor', [
            'eventId' => $eventId,
            'find' => $find,
            'found' => $found instanceof Refusal ? null : $found,
            'refusal' => $refusal,
            'etag' => $event instanceof CalendarEvent ? $event->etag : null,
            'ranges' => $event instanceof CalendarEvent && $event->ranges?->thisAndFollowing !== null ? $event->ranges : null,
        ])->render(), $refusal === null ? 200 : AdminAnswers::statusOf($refusal));
    }
}
