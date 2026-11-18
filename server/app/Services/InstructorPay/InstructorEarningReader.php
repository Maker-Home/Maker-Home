<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Enums\InstructorPay\InstructorEarningStatus;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningApproval;
use App\Models\People\Person;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Reads what instructors earned (docs/design.md INS-4, INS-5, P6): one line by its id, a page of lines,
 * and the lines that wait for approval. An earning's status is worked out from its approval each time:
 * waiting while it has none, approved once it has one. While the migration that adds the tables is
 * pending, there are none.
 */
final readonly class InstructorEarningReader
{
    /**
     * @param  PayArrangementTables  $tables  Whether the tables are there yet.
     * @param  CursorPager  $pager  Pages the lists and seals their cursors.
     */
    public function __construct(
        private PayArrangementTables $tables,
        private CursorPager $pager,
    ) {}

    /**
     * One line, by its public id; null for none.
     *
     * @param  string  $publicId  The id.
     */
    public function find(string $publicId): ?InstructorEarning
    {
        if (! $this->tables->earningsAreThere()) {
            return null;
        }

        return InstructorEarning::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of lines, the oldest first.
     *
     * @param  ?string  $personId  The instructor's public id; null for every one.
     * @param  ?string  $eventId  The class's public id; null for every one.
     * @param  ?InstructorEarningStatus  $status  Their status; null for both.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<InstructorEarning>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(?string $personId, ?string $eventId, ?InstructorEarningStatus $status, PageRequest $page): Page|Refusal
    {
        if (! $this->tables->earningsAreThere()) {
            return new Page([], null);
        }
        $query = InstructorEarning::query()->orderBy('id');
        if ($personId !== null) {
            $query->whereIn('person_id', Person::query()->where('public_id', $personId)->select('id'));
        }
        if ($eventId !== null) {
            $query->whereIn('event_id', Event::query()->where('public_id', $eventId)->select('id'));
        }
        if ($status !== null) {
            $approved = InstructorEarningApproval::query()->select('instructor_earning_id');
            if ($status === InstructorEarningStatus::Approved) {
                $query->whereIn('id', $approved);
            } else {
                $query->whereNotIn('id', $approved);
            }
        }

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<InstructorEarning>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * The lines that wait for approval, the oldest first.
     *
     * @return Builder<InstructorEarning>
     */
    public function waiting(): Builder
    {
        return InstructorEarning::query()->whereNotIn('id', InstructorEarningApproval::query()->select('instructor_earning_id'))->orderBy('id');
    }

    /**
     * The approved of some lines, in one statement.
     *
     * @param  list<int>  $earningKeys  The lines' row keys.
     * @return list<int> The row keys of those approved.
     */
    public function approvedOf(array $earningKeys): array
    {
        if ($earningKeys === []) {
            return [];
        }

        return array_values(array_map(intval(...), InstructorEarningApproval::query()->whereIn('instructor_earning_id', $earningKeys)->pluck('instructor_earning_id')->all()));
    }

    /**
     * Some lines by their row keys, in one statement.
     *
     * @param  list<int>  $earningKeys  The lines' row keys.
     * @return array<int, InstructorEarning> By row key.
     */
    public function correctedOf(array $earningKeys): array
    {
        if ($earningKeys === []) {
            return [];
        }
        $lines = [];
        foreach (InstructorEarning::query()->whereKey($earningKeys)->get()->all() as $line) {
            $lines[$line->id] = $line;
        }

        return $lines;
    }
}
