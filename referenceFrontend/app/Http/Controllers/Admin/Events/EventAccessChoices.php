<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\EventAccess;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\Tool;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\AreaTree;
use App\Support\Admin\PlaceShown;
use App\Support\Api\ShownRefusal;

/**
 * The places the Access fields offer (docs/design.md EVT-34; resources/views/admin/shared/eventAccessFields.blade.php):
 * the areas from listAreas, drawn as their tree, and the tools from listTools, by name, each one page of
 * the largest the API gives, without the retired ones. Both are asked only of an admin who holds the
 * permission the server checks every place named against today, `access.area.view`: the server reaches a
 * tool through its area, so an admin without it would be refused every tool ticked. A place already set
 * that the list does not offer, past the page or retired since, is drawn after the list by the name the
 * server answered, a retired one marked so, so the admin sees it ticked and may take it off. A list the
 * admin may not see is null, and the partial draws it disabled.
 */
final readonly class EventAccessChoices
{
    /** The most of each offered: the largest page the API gives. */
    public const int MOST = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $person  What the admin may see.
     * @param  RefusalsForPeople  $refusals  A refused list as the form shows it.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The choices, around what is set now.
     *
     * @param  ?EventAccess  $access  What is set now, as the server answered it; null for a new course.
     * @return array{areas: list<array{id: string, name: string, depth: int, retired: bool}>|ShownRefusal|null, tools: list<array{id: string, name: string, retired: bool}>|ShownRefusal|null}
     */
    public function around(?EventAccess $access): array
    {
        return ['areas' => $this->areas($access), 'tools' => $this->tools($access)];
    }

    /**
     * The areas as their tree, and after it those set that it does not offer.
     *
     * @param  ?EventAccess  $access  What is set now.
     * @return list<array{id: string, name: string, depth: int, retired: bool}>|ShownRefusal|null Null for an admin who may not see areas.
     */
    private function areas(?EventAccess $access): array|ShownRefusal|null
    {
        if (! $this->person->holds(PermissionKey::AccessAreaView)) {
            return null;
        }
        $listed = $this->api->listAreas(limit: self::MOST);
        if ($listed instanceof Refusal) {
            return $this->refusals->forPerson($listed, 'listAreas');
        }
        $retired = [];
        foreach ($listed->items as $listedArea) {
            $retired[$listedArea->id] = $listedArea->retiredAt !== null;
        }
        $rows = [];
        foreach (AreaTree::of(array_map(PlaceShown::ofArea(...), $listed->items))->choicesFor(null)->rows as ['area' => $area, 'depth' => $depth]) {
            $rows[$area->id] = ['id' => $area->id, 'name' => $area->name, 'depth' => $depth, 'retired' => false];
        }
        foreach ($access === null ? [] : $access->areas as $area) {
            $rows[$area->id] ??= ['id' => $area->id, 'name' => $area->name, 'depth' => 0, 'retired' => $retired[$area->id] ?? false];
        }

        return array_values($rows);
    }

    /**
     * The tools by name, and after them those set that the list does not offer.
     *
     * @param  ?EventAccess  $access  What is set now.
     * @return list<array{id: string, name: string, retired: bool}>|ShownRefusal|null Null for an admin who may not name places.
     */
    private function tools(?EventAccess $access): array|ShownRefusal|null
    {
        if (! $this->person->holds(PermissionKey::AccessAreaView)) {
            return null;
        }
        $listed = $this->api->listTools(limit: self::MOST);
        if ($listed instanceof Refusal) {
            return $this->refusals->forPerson($listed, 'listTools');
        }
        $retired = [];
        foreach ($listed->items as $listedTool) {
            $retired[$listedTool->id] = $listedTool->retiredAt !== null;
        }
        $tools = array_values(array_filter($listed->items, static fn (Tool $tool): bool => $tool->retiredAt === null));
        usort($tools, static fn (Tool $one, Tool $other): int => [mb_strtolower($one->name), $one->id] <=> [mb_strtolower($other->name), $other->id]);
        $rows = [];
        foreach ($tools as $tool) {
            $rows[$tool->id] = ['id' => $tool->id, 'name' => $tool->name, 'retired' => false];
        }
        foreach ($access === null ? [] : $access->tools as $line) {
            $rows[$line->tool->id] ??= ['id' => $line->tool->id, 'name' => $line->tool->name, 'retired' => $retired[$line->tool->id] ?? false];
        }

        return array_values($rows);
    }
}
