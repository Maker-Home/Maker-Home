<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\Capabilities\SearchAsk;
use App\Contracts\Capabilities\SearchCollection;
use App\Contracts\Capabilities\SearchDocument;
use App\Contracts\Capabilities\SearchField;
use App\Contracts\Capabilities\SearchHit;
use App\Contracts\Capabilities\SearchWeight;
use App\Contracts\PermissionAnswer;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Models\Courses\Course;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Search\MarkedText;
use App\Support\Search\SearchLine;

/**
 * What the courses part offers search (docs/design.md ADM-13, D212): the group Courses, found by an admin
 * who may see the courses. A document holds a course's name and description, and nothing else. The lines
 * are the final check: each course is read again as a course's own read gives it, and one retired is
 * past, drawn greyed and last.
 */
final readonly class CoursesSearchSource implements SearchSource
{
    /** The collection's name at the engine. */
    public const string COLLECTION = 'courses';

    /**
     * @param  PermissionAnswer  $permissions  Who may see the courses.
     */
    public function __construct(private PermissionAnswer $permissions) {}

    /**
     * Courses.
     */
    #[\Override]
    public function group(): SearchGroup
    {
        return SearchGroup::Courses;
    }

    /**
     * The name and the description, searched.
     */
    #[\Override]
    public function collection(): SearchCollection
    {
        return new SearchCollection(self::COLLECTION, [SearchField::searchedText('name'), SearchField::searchedText('description')]);
    }

    /**
     * A course.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [(new Course)->auditRecordKind()];
    }

    /**
     * The course itself.
     *
     * @param  ChangedRecord  $record  The record.
     * @return list<string>
     */
    #[\Override]
    public function fedBy(ChangedRecord $record): array
    {
        return [$record->publicId];
    }

    /**
     * Every course, retired ones among them, in the byte order of their ids.
     *
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function ids(?string $after, int $limit): array
    {
        $query = Course::query()->orderByRaw('public_id collate "C"')->limit($limit);
        if ($after !== null) {
            $query->whereRaw('public_id collate "C" > ?', [$after]);
        }

        return array_values(array_map(strval(...), $query->pluck('public_id')->all()));
    }

    /**
     * Each course by its name and description.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<SearchDocument>
     */
    #[\Override]
    public function documents(array $ids): array
    {
        return array_map(static fn (Course $course): SearchDocument => new SearchDocument($course->public_id, ['name' => $course->name, 'description' => $course->description]), $this->courses($ids));
    }

    /**
     * The name and the description, for a caller who may see the courses; null for anyone else.
     *
     * @param  Caller  $caller  Who asked.
     * @param  string  $words  The words.
     * @param  int  $limit  The most to ask for.
     * @param  int  $offset  The place to start from.
     */
    #[\Override]
    public function ask(Caller $caller, string $words, int $limit, int $offset): ?SearchAsk
    {
        if (! $this->seesCourses($caller)) {
            return null;
        }

        return new SearchAsk($this->collection(), $words, [new SearchWeight('name', 2), new SearchWeight('description')], [], $limit, $offset);
    }

    /**
     * A line for each course found, by its name: one retired is past.
     *
     * @param  Caller  $caller  Who asked.
     * @param  list<SearchHit>  $hits  The hits.
     * @return list<SearchLine>
     */
    #[\Override]
    public function lines(Caller $caller, array $hits): array
    {
        if ($hits === [] || ! $this->seesCourses($caller)) {
            return [];
        }
        $courses = [];
        foreach ($this->courses(array_map(static fn (SearchHit $hit): string => $hit->id, $hits)) as $course) {
            $courses[$course->public_id] = $course;
        }
        $lines = [];
        foreach ($hits as $hit) {
            $course = $courses[$hit->id] ?? null;
            if ($course !== null) {
                $lines[] = new SearchLine($hit->id, MarkedText::marking($course->name, $hit->matched['name'] ?? []), $course->retired_at === null ? null : new MarkedText('Retired'), $course->retired_at !== null);
            }
        }

        return $lines;
    }

    /**
     * Whether the caller may see the courses.
     *
     * @param  Caller  $caller  Who asked.
     */
    private function seesCourses(Caller $caller): bool
    {
        return $this->permissions->holdsForEveryRecord($caller, Permission::EventsCourseView) === true;
    }

    /**
     * The courses of some ids, in one read.
     *
     * @param  list<string>  $ids  The public ids.
     * @return list<Course>
     */
    private function courses(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(Course::query()->whereIn('public_id', $ids)->orderBy('id')->get()->all());
    }
}
