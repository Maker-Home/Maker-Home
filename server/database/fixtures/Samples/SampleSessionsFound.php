<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\Sessions\SessionState;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionLists;
use App\Services\Sessions\SessionRepository;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use App\Support\Sessions\CalendarFilter;
use App\Support\Sessions\CategoryDetails;

/**
 * The sessions of the sample set that are there already, read through the events part's list of sessions as a
 * caller who reads every session reads it, every state included: those that name one of the set's categories, by title, each title's
 * first first.
 */
final readonly class SampleSessionsFound
{
    /**
     * @param  SessionLists  $lists  The list of sessions.
     * @param  SessionRepository  $repository  Each session's title.
     */
    public function __construct(
        private SessionLists $lists,
        private SessionRepository $repository,
    ) {}

    /**
     * The sessions that name one of some categories, by title, with the start of each.
     *
     * @param  array<string, CategoryDetails>  $categories  The categories.
     * @return array<string, list<array{event: Session, start: \DateTimeImmutable}>>
     */
    public function byTitle(array $categories): array
    {
        $sessions = [];
        foreach ($categories as $category) {
            foreach (AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->lists->calendar(new CalendarFilter(null, null, categoryId: $category->id, states: SessionState::cases()), true, $page, everySession: true)) as $session) {
                $sessions[$session->id] = $session;
            }
        }
        $found = [];
        foreach ($sessions as $session) {
            $found[$this->repository->rulesOf($session)->title][] = ['event' => $session, 'start' => $session->starts_at->toDateTimeImmutable()];
        }
        foreach ($found as $title => $list) {
            usort($list, static fn (array $one, array $other): int => $one['start'] <=> $other['start']);
            $found[$title] = $list;
        }

        return $found;
    }
}
