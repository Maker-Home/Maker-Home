<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiPool;
use App\ApiClient\Certification;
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
 * deleted; within them, its area to such a person who may also list the areas, whose choices that list
 * gives; and the app permissions it grants and where they reach, to a person who may set them, the global
 * admin permission's alone, and read the catalogue of permissions, on one not deleted, and on a new one who
 * may also make it. Its two programs are
 * set on the program's page and are only shown here. What it grants decides access, so this is the one
 * place it is decided. A group closed is drawn disabled with the kit's sentence and sends
 * nothing, not even the values it was drawn with, so the save has nothing of it to read. The save leaves a
 * group out by itself only where the token was read and says the person may not make its call
 * ({@see readsAtSave()}): where the token cannot be read, what was typed is sent and the server decides.
 *
 * What the page draws ({@see drawn()}): each list a group offers is read once the certification is given,
 * and a list refused or not read costs its group alone, which is drawn closed with the refusal in it, while
 * the rest of the page draws. What an area requires, agreements signed among it, is the area's own
 * (ACC-30, CERT-15): an agreement that an area not retired requires is offered neither as a requirement
 * nor as a document the certification carries, though one already named is still drawn.
 */
final readonly class CertificationScreen
{
    /** How many agreements are offered: the largest page the API gives. */
    private const int AGREEMENTS_READ = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $person  What the person may do.
     * @param  Places  $places  The areas.
     * @param  CarriedDocuments  $documents  The documents an existing certification may carry.
     * @param  PermissionCatalogue  $catalogue  The grid of permissions.
     * @param  RefusalsForPeople  $refusals  A refused list, as the page shows it.
     * @param  AreaAgreements  $areaAgreements  The agreements the areas require, which the page does not offer as the certification's own.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $person,
        private Places $places,
        private CarriedDocuments $documents,
        private PermissionCatalogue $catalogue,
        private RefusalsForPeople $refusals,
        private AreaAgreements $areaAgreements,
    ) {}

    /**
     * Which groups of the form are open to the person: `fields`, its own fields, its requirements and its
     * documents; `areas`, its area; `grid`, the app permissions it grants.
     * Nothing is open on a deleted certification. On a new one the grid is open to a person who may make it
     * and set what it carries, since Create sends both.
     *
     * @param  ?Certification  $certification  The certification as read; null for a new one.
     * @return array{fields: bool, areas: bool, grid: bool}
     */
    public function fieldsOpen(?Certification $certification): array
    {
        $deleted = $certification !== null && $certification->retiredAt !== null;
        $fields = ! $deleted && $this->person->mayCall($certification === null ? 'createCertification' : 'changeCertification');

        return [
            'fields' => $fields,
            'areas' => $fields && $this->person->mayCall('listAreas'),
            'grid' => ! $deleted && ($certification !== null || $fields) && $this->person->mayCall('setCertificationPermissions') && $this->person->mayCall('listPermissions'),
        ];
    }

    /**
     * Which groups a save reads from what was sent: each but where the token was read and says the person
     * may not make its call. A group drawn closed sends nothing to read whatever this says.
     *
     * @return array{fields: bool, areas: bool, grid: bool}
     */
    public function readsAtSave(): array
    {
        return [
            'fields' => ! $this->person->knownNotPermitted('changeCertification'),
            'areas' => ! $this->person->knownNotPermitted('listAreas'),
            'grid' => ! $this->person->knownNotPermitted('setCertificationPermissions'),
        ];
    }

    /**
     * What the form draws: which groups are open, and what each offers or the refusal of what it reads.
     * Areas are offered as their tree, the agreements a requirement may name, the documents the
     * certification may carry, none chosen on a new one, each but an agreement an area requires, and the grid of permissions; each null where its
     * group is closed and nothing was read. A list refused closes its group alone, with the refusal.
     * The grid is read wherever the person may read the catalogue, so where the group is closed it is
     * drawn disabled, never left out.
     *
     * @param  ?Certification  $certification  The certification as read; null for a new one.
     * @param  Request  $request  The request, with what the form's last sending left.
     * @return array{open: array{fields: bool, areas: bool, grid: bool}, areas: ?list<array{area: PlaceShown, depth: int}>, areasRefused: ?ShownRefusal, agreements: array<string, string>, agreementsRefused: ?ShownRefusal, documentRows: list<array{id: string, title: string, mustBeSigned: bool, chosen: bool, position: string}>|ShownRefusal|null, grid: ?PermissionGrid, gridRefused: ?ShownRefusal}
     */
    public function drawn(?Certification $certification, Request $request): array
    {
        $open = $this->fieldsOpen($certification);
        // What the open fields offer, and the grid, asked together and sent in one round.
        $askedAreas = $open['areas'] ? Places::askAreas($this->pool) : null;
        $askedAgreements = $open['fields'] ? $this->pool->listDocuments(signing: true, limit: self::AGREEMENTS_READ) : null;
        $drawsGrid = $this->person->mayCall('listPermissions');
        if ($drawsGrid) {
            $this->catalogue->askAll();
        }
        $areas = null;
        $areaList = null;
        $areasRefused = null;
        if ($askedAreas !== null) {
            $listed = $this->places->allFrom(HardwareLocationType::Area, $askedAreas->answer());
            if ($listed instanceof Refusal) {
                $areasRefused = $this->refusals->forPerson($listed, 'listAreas');
                $open['areas'] = false;
            } else {
                $areaList = $listed;
                $areas = AreaTree::of($listed)->choicesFor(null)->rows;
            }
        }
        $areaAgreements = $open['fields'] && $areaList !== null ? $this->areaAgreements->ids($areaList) : [];
        $held = $certification === null ? [] : $certification->requirements;
        $agreements = RequirementRows::choices([], $held);
        $agreementsRefused = null;
        if ($askedAgreements !== null) {
            $listed = $askedAgreements->answer();
            if ($listed instanceof Refusal) {
                $agreementsRefused = $this->refusals->forPerson($listed, 'listDocuments');
            } else {
                $agreements = RequirementRows::choices($listed->items, $held, $areaAgreements);
            }
        }
        $documentRows = $open['fields'] ? $this->documents->rows($certification === null ? [] : $certification->documents, $request, leftOut: $areaAgreements) : null;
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
            'agreements' => $agreements,
            'agreementsRefused' => $agreementsRefused,
            'documentRows' => $documentRows,
            'grid' => $grid,
            'gridRefused' => $gridRefused,
        ];
    }
}
