<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiClient;
use App\ApiClient\DirectorySyncList;
use App\ApiClient\DirectorySyncTransport;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\DirectorySyncs\DirectorySyncTransports;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * What the Synced course directory card of a course's page draws (docs/design.md SLK-4, SLK-12,
 * listDirectorySyncs): the directory syncs that follow the people who completed the course, read with the
 * set `completedCourse` and the course's id, or the list's refusal as the page shows it; null for a person
 * who may not call `listDirectorySyncs`, for whom nothing is read. Where the course has none, the chat services
 * that sync channels ({@see DirectorySyncTransports}), which name the card's button, drawn disabled where
 * there is none; empty otherwise. The page draws the button and Stop syncing disabled where the person may not
 * make their call (`createDirectorySync`, `removeDirectorySync`).
 */
final readonly class CourseDirectorySyncCard
{
    /** The part of the course's page the button's save and Stop syncing redraw. */
    public const string PART = 'courseDirectorySync';

    /** The most directory syncs the card reads: a course usually has one. */
    private const int MOST = 50;

    /**
     * @param  ApiClient  $api  The API.
     * @param  DirectorySyncTransports  $services  The chat services that sync channels.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  RefusalsForPeople  $refusals  The list's refusal, as the page shows it.
     */
    public function __construct(
        private ApiClient $api,
        private DirectorySyncTransports $services,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The card's facts.
     *
     * @param  string  $courseId  The course's id.
     * @return array{list: DirectorySyncList|ShownRefusal|null, services: list<DirectorySyncTransport>}
     */
    public function of(string $courseId): array
    {
        $list = null;
        $services = [];
        if ($this->access->mayCall('listDirectorySyncs')) {
            $listed = $this->api->listDirectorySyncs(PeopleSetKey::CompletedCourse, $courseId, limit: self::MOST);
            $list = $listed instanceof Refusal ? $this->refusals->forPerson($listed, 'listDirectorySyncs') : $listed;
            $services = $list instanceof DirectorySyncList && $list->items === [] ? $this->services->orNone() : [];
        }

        return [
            'list' => $list,
            'services' => $services,
        ];
    }
}
