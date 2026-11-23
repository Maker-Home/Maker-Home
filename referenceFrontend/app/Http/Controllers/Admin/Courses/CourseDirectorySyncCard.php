<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiClient;
use App\ApiClient\DirectorySyncList;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * What the Channel card of a course's page draws (docs/design.md SLK-4, SLK-12, listDirectorySyncs):
 * the directory syncs that follow the people who completed the course, read with the set
 * `completedCourse` and the course's id, or the list's refusal as the page shows it; null for a person who
 * may not see channels, for whom nothing is read. Add a channel and Delete need managing channels, and
 * are drawn disabled where the person does not hold it.
 */
final readonly class CourseDirectorySyncCard
{
    /** The part of the course's page Add a channel's save and Delete redraw. */
    public const string PART = 'courseChannel';

    /** The most channels the card reads: a course usually has one. */
    private const int MOST = 50;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  RefusalsForPeople  $refusals  The list's refusal, as the page shows it.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The card's facts.
     *
     * @param  string  $courseId  The course's id.
     * @return array{list: DirectorySyncList|ShownRefusal|null, mayManage: bool}
     */
    public function of(string $courseId): array
    {
        $list = null;
        if ($this->access->holds(PermissionKey::MessagesDirectorySyncView)) {
            $listed = $this->api->listDirectorySyncs(PeopleSetKey::CompletedCourse, $courseId, limit: self::MOST);
            $list = $listed instanceof Refusal ? $this->refusals->forPerson($listed, 'listDirectorySyncs') : $listed;
        }

        return [
            'list' => $list,
            'mayManage' => $this->access->holds(PermissionKey::MessagesDirectorySyncManage),
        ];
    }
}
