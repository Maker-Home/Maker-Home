<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiPool;
use App\ApiClient\Certification;
use App\ApiClient\Course;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Documents\CarriedDocuments;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\PermissionCatalogue;
use App\Services\Admin\Places;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\AreaTree;
use App\Support\Admin\Permissions\PermissionGrid;
use App\Support\Admin\PlaceShown;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * What a certification's page, and a new certification's, opens to the person and draws (docs/design.md
 * CERT-1, CERT-2, CERT-6, CERT-7, CERT-15, PRM-3, PRM-7), written once for the view and for the save.
 *
 * Who may change what ({@see fieldsOpen()}): the certification's own fields, its requirements and its
 * documents to a person who may change a certification (createCertification for a new one), on one not
 * deleted; within them, the area it is managed from to such a person who may also list the areas, and its
 * two courses to one who may also list the courses, whose choices those lists give; and what it carries,
 * its permissions and where they reach, to a person who may set them, the global admin permission's
 * alone, and read the catalogue of permissions, on one not deleted. What it gives decides access, so this
 * is the one place it is decided. A group closed is drawn disabled with the kit's sentence and sends
 * nothing, not even the values it was drawn with, so the save has nothing of it to read. The save leaves a
 * group out by itself only where the token was read and says the person may not make its call
 * ({@see readsAtSave()}): where the token cannot be read, what was typed is sent and the server decides.
 *
 * What the page draws ({@see drawn()}): each list a group offers is read once the certification is given,
 * and a list refused or not read costs its group alone, which is drawn closed with the refusal in it, while
 * the rest of the page draws.
 */
final readonly class CertificationScreen
{
    /** How many courses are offered: the largest page the API gives. */
    private const int COURSES_READ = 200;

    /** How many agreements are offered: the largest page the API gives. */
    private const int AGREEMENTS_READ = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $person  What the person may do.
     * @param  Places  $places  The areas.
     * @param  CarriedDocuments  $documents  The documents an existing certification may carry.
     * @param  PermissionCatalogue  $catalogue  The grid of permissions.
     * @param  RefusalsForPeople  $refusals  A refused list, as the page shows it.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $person,
        private Places $places,
        private CarriedDocuments $documents,
        private PermissionCatalogue $catalogue,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * Which groups of the form are open to the person: `fields`, its own fields, its requirements and its
     * documents; `areas`, the area it is managed from; `courses`, its two courses; `grid`, what it carries.
     * Nothing is open on a deleted certification, and a new one has no grid.
     *
     * @param  ?Certification  $certification  The certification as read; null for a new one.
     * @return array{fields: bool, areas: bool, courses: bool, grid: bool}
     */
    public function fieldsOpen(?Certification $certification): array
    {
        $deleted = $certification !== null && $certification->retiredAt !== null;
        $fields = ! $deleted && $this->person->mayCall($certification === null ? 'createCertification' : 'changeCertification');

        return [
            'fields' => $fields,
            'areas' => $fields && $this->person->mayCall('listAreas'),
            // listCourses is public; the course choices are read for a holder of what readCourseNeighbors asks, the permission to read every course.
            'courses' => $fields && $this->person->mayCall('readCourseNeighbors'),
            'grid' => $certification !== null && ! $deleted && $this->person->mayCall('setCertificationPermissions') && $this->person->mayCall('listPermissions'),
        ];
    }

    /**
     * Which groups a save reads from what was sent: each but where the token was read and says the person
     * may not make its call. A group drawn closed sends nothing to read whatever this says.
     *
     * @return array{fields: bool, areas: bool, courses: bool, grid: bool}
     */
    public function readsAtSave(): array
    {
        return [
            'fields' => ! $this->person->knownNotPermitted('changeCertification'),
            'areas' => ! $this->person->knownNotPermitted('listAreas'),
            'courses' => ! $this->person->knownNotPermitted('listCourses'),
            'grid' => ! $this->person->knownNotPermitted('setCertificationPermissions'),
        ];
    }

    /**
     * What the form draws: which groups are open, and what each offers or the refusal of what it reads.
     * Areas are offered as their tree, courses not retired, the agreements a requirement may name, the
     * documents an existing certification may carry, and the grid of permissions; each null where its
     * group is closed and nothing was read. A list refused closes its group alone, with the refusal.
     * The grid is read wherever the person may read the catalogue, so where the group is closed it is
     * drawn disabled, never left out.
     *
     * @param  ?Certification  $certification  The certification as read; null for a new one.
     * @param  Request  $request  The request, with what the form's last sending left.
     * @return array{open: array{fields: bool, areas: bool, courses: bool, grid: bool}, areas: ?list<array{area: PlaceShown, depth: int}>, areasRefused: ?ShownRefusal, courses: ?list<Course>, coursesRefused: ?ShownRefusal, agreements: array<string, string>, agreementsRefused: ?ShownRefusal, documentRows: list<array{id: string, title: string, mustBeSigned: bool, chosen: bool, position: string}>|ShownRefusal|null, grid: ?PermissionGrid, gridRefused: ?ShownRefusal}
     */
    public function drawn(?Certification $certification, Request $request): array
    {
        $open = $this->fieldsOpen($certification);
        // What the open fields offer, and the grid, asked together and sent in one round.
        $askedAreas = $open['areas'] ? Places::askAreas($this->pool) : null;
        $askedCourses = $open['courses'] ? $this->pool->listCourses(limit: self::COURSES_READ) : null;
        $askedAgreements = $open['fields'] ? $this->pool->listDocuments(signing: true, limit: self::AGREEMENTS_READ) : null;
        $drawsGrid = $certification !== null && $this->person->mayCall('listPermissions');
        if ($drawsGrid) {
            $this->catalogue->askAll();
        }
        $areas = null;
        $areasRefused = null;
        if ($askedAreas !== null) {
            $listed = $this->places->allFrom(HardwareLocationType::Area, $askedAreas->answer());
            if ($listed instanceof Refusal) {
                $areasRefused = $this->refusals->forPerson($listed, 'listAreas');
                $open['areas'] = false;
            } else {
                $areas = AreaTree::of($listed)->choicesFor(null)->rows;
            }
        }
        $courses = null;
        $coursesRefused = null;
        if ($askedCourses !== null) {
            $listed = $askedCourses->answer();
            if ($listed instanceof Refusal) {
                $coursesRefused = $this->refusals->forPerson($listed, 'listCourses');
                $open['courses'] = false;
            } else {
                $courses = array_values(array_filter($listed->items, static fn (Course $course): bool => $course->retiredAt === null));
            }
        }
        $held = $certification === null ? [] : $certification->requirements;
        $agreements = RequirementRows::choices([], $held);
        $agreementsRefused = null;
        if ($askedAgreements !== null) {
            $listed = $askedAgreements->answer();
            if ($listed instanceof Refusal) {
                $agreementsRefused = $this->refusals->forPerson($listed, 'listDocuments');
            } else {
                $agreements = RequirementRows::choices($listed->items, $held);
            }
        }
        $documentRows = $certification !== null && $open['fields'] ? $this->documents->rows($certification->documents, $request) : null;
        $grid = null;
        $gridRefused = null;
        if ($drawsGrid) {
            $read = $this->catalogue->grid();
            if ($read instanceof Refusal) {
                $gridRefused = $this->refusals->forPerson($read, 'listPermissions');
                $open['grid'] = false;
            } else {
                $grid = $read;
            }
        }

        return [
            'open' => $open,
            'areas' => $areas,
            'areasRefused' => $areasRefused,
            'courses' => $courses,
            'coursesRefused' => $coursesRefused,
            'agreements' => $agreements,
            'agreementsRefused' => $agreementsRefused,
            'documentRows' => $documentRows,
            'grid' => $grid,
            'gridRefused' => $gridRefused,
        ];
    }
}
