<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\ActorOrigin;
use App\Enums\Imports\ImportLinkType;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Services\Audit\AuditReader;

/**
 * The courses an import source's events made, with the source's events that are classes of each and
 * whether a person has changed each one's description since (docs/design.md MIG-6, MIG-25, EVT-1): what a
 * one-off reads to bring the descriptions the import wrote up to what the source holds now.
 *
 * A course is one in use that a live link of type `course` from the source leads to. Its events are those
 * a live link of type `event` from the source leads to whose course it is, by the source's ids for them. Its
 * description was changed by a person where an entry of the audit trail after the one that made it changed
 * `description`, from anywhere but the command line, since the command line changes a course's
 * description only through the one-off that refreshes it.
 */
final readonly class ImportedCourseDescriptions
{
    /** The field of a course, as the trail names it, that a person may have changed. */
    private const string FIELD = 'description';

    /**
     * @param  ImportLinks  $links  The source's links to courses and events.
     * @param  AuditReader  $audit  Whether a person changed a course's description.
     */
    public function __construct(
        private ImportLinks $links,
        private AuditReader $audit,
    ) {}

    /**
     * The courses a source made, in name order.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @return list<array{course: Course, eventIds: list<string>, changedByPerson: bool}> Each course, the
     *                                                                                    source's ids for
     *                                                                                    its events, and
     *                                                                                    whether a person
     *                                                                                    changed its
     *                                                                                    description.
     */
    public function of(int $pluginId): array
    {
        $courseKeys = array_values(array_unique($this->links->linkedOfType($pluginId, ImportLinkType::Course)));
        if ($courseKeys === []) {
            return [];
        }
        $courses = Course::query()->whereIn('id', $courseKeys)->whereNull('retired_at')->orderBy('name')->orderBy('id')->get()->all();
        $eventIds = [];
        $linkedEvents = array_flip($this->links->linkedOfType($pluginId, ImportLinkType::Event));
        if ($linkedEvents !== []) {
            foreach (array_chunk(array_keys($linkedEvents), 1000) as $chunk) {
                foreach (Event::query()->whereIn('id', $chunk)->whereIn('course_id', $courseKeys)->orderBy('id')->get(['id', 'course_id']) as $event) {
                    $eventIds[(int) $event->course_id][] = (string) $linkedEvents[$event->id];
                }
            }
        }
        $changed = array_flip($this->audit->changedSinceMade(
            (new Course)->getAuditRecordType(),
            self::FIELD,
            array_values(array_map(static fn (Course $course): string => $course->public_id, $courses)),
            ActorOrigin::CommandLine,
        ));

        return array_values(array_map(static fn (Course $course): array => [
            'course' => $course,
            'eventIds' => $eventIds[$course->id] ?? [],
            'changedByPerson' => isset($changed[$course->public_id]),
        ], $courses));
    }
}
