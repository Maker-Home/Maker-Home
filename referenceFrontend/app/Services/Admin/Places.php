<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\AccessArea;
use App\ApiClient\AccessAreaList;
use App\ApiClient\AgeLine;
use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\AreaRetirementPreview;
use App\ApiClient\ChangeAreaRequest;
use App\ApiClient\ChangeToolRequest;
use App\ApiClient\CreateAreaRequest;
use App\ApiClient\CreateToolRequest;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\HardwareState;
use App\ApiClient\HoldingLimitType;
use App\ApiClient\Omitted;
use App\ApiClient\PendingCall;
use App\ApiClient\PermissionHolderList;
use App\ApiClient\PostalAddressInput;
use App\ApiClient\Refusal;
use App\ApiClient\SetAreaAgeLinesRequest;
use App\ApiClient\SetAreaAgeLinesRequestAgeLines;
use App\ApiClient\SetToolAgeLinesRequest;
use App\ApiClient\SetToolAgeLinesRequestAgeLines;
use App\ApiClient\TakeAreaOutOfServiceRequest;
use App\ApiClient\TakeToolOutOfServiceRequest;
use App\ApiClient\Tool;
use App\ApiClient\ToolList;
use App\ApiClient\ToolSessionMode;
use App\Support\Admin\AreaStewards;
use App\Support\Admin\PlaceShown;
use App\Support\Api\OperationPermission;

/**
 * The tools and areas through the API, by type (docs/design.md ACC-29, ACC-12, D284, D285): the one place
 * the pages of tools and of areas call their operations, each answer turned into what the pages draw
 * ({@see PlaceShown}), the lists of tools and areas the pages draw and the forms offer as choices, and who
 * looks after each area, read from the holders of the permission to manage areas.
 */
final readonly class Places
{
    /** The most pages a list of choices reads. */
    public const int MOST_PAGES = 5;

    /** The records on one page of a list of choices. */
    private const int PAGE_SIZE = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(private ApiClient $api, private ApiPool $pool) {}

    /**
     * Every tool or area the person may see, up to {@see MOST_PAGES} pages, for a form's choices: those not
     * retired, or the retired ones alone.
     *
     * @param  HardwareLocationType  $type  Tools or areas.
     * @param  bool  $retired  The retired ones alone; false for those not retired.
     * @return list<PlaceShown>|Refusal
     */
    public function all(HardwareLocationType $type, bool $retired = false): array|Refusal
    {
        return $this->allFrom($type, self::askAll($this->pool, $type, $retired)->answer(), $retired);
    }

    /**
     * The first page of the tools or the areas the person may see, added to the request's pool, as
     * {@see all()} reads it; {@see allFrom()} reads on from its answer.
     *
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  HardwareLocationType  $type  Tools or areas.
     * @param  bool  $retired  The retired ones alone; false for those not retired.
     * @return PendingCall<ToolList>|PendingCall<AccessAreaList>
     */
    public static function askAll(ApiPool $pool, HardwareLocationType $type, bool $retired = false): PendingCall
    {
        return $type === HardwareLocationType::Tool ? $pool->listTools(retired: $retired ?: null, limit: self::PAGE_SIZE) : self::askAreas($pool, $retired);
    }

    /**
     * The first page of the areas the person may see, added to the request's pool, as {@see all()} reads
     * it; {@see allFrom()} reads on from its answer.
     *
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  bool  $retired  The retired ones alone; false for those not retired.
     * @return PendingCall<AccessAreaList>
     */
    public static function askAreas(ApiPool $pool, bool $retired = false): PendingCall
    {
        return $pool->listAreas(retired: $retired ?: null, limit: self::PAGE_SIZE);
    }

    /**
     * Every tool or area the person may see, up to {@see MOST_PAGES} pages, read on from a first page
     * already answered.
     *
     * @param  HardwareLocationType  $type  Tools or areas.
     * @param  ToolList|AccessAreaList|Refusal  $page  The first page, of the largest size, as the API answered it.
     * @param  bool  $retired  Whether the first page was of the retired ones alone, as the pages after it are asked.
     * @return list<PlaceShown>|Refusal
     */
    public function allFrom(HardwareLocationType $type, ToolList|AccessAreaList|Refusal $page, bool $retired = false): array|Refusal
    {
        $all = [];
        $pages = 0;
        while (true) {
            if ($page instanceof Refusal) {
                return $page;
            }
            array_push($all, ...array_map(self::shown(...), $page->items));
            $cursor = $page->nextCursor;
            $pages++;
            if ($cursor === null || $pages >= self::MOST_PAGES) {
                return $all;
            }
            $page = $type === HardwareLocationType::Tool ? $this->pool->listTools(retired: $retired ?: null, cursor: $cursor, limit: self::PAGE_SIZE)->answer() : $this->pool->listAreas(retired: $retired ?: null, cursor: $cursor, limit: self::PAGE_SIZE)->answer();
        }
    }

    /**
     * Every area the person may manage, as the API answers it, up to {@see MOST_PAGES} pages: where they may
     * move tools, hardware and other areas to.
     *
     * @return list<PlaceShown>|Refusal
     */
    public function manageableAreas(): array|Refusal
    {
        $all = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->pool->listAreas(manageable: true, cursor: $cursor, limit: self::PAGE_SIZE)->answer();
            if ($page instanceof Refusal) {
                return $page;
            }
            array_push($all, ...array_map(self::shown(...), $page->items));
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return $all;
    }

    /**
     * The ids of the areas that hardware which is not retired is located at, among the hardware the person
     * may see, up to {@see MOST_PAGES} pages.
     *
     * @return list<string>|Refusal
     */
    public function areasWithHardware(): array|Refusal
    {
        $ids = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->pool->listHardware(cursor: $cursor, limit: self::PAGE_SIZE)->answer();
            if ($page instanceof Refusal) {
                return $page;
            }
            foreach ($page->items as $piece) {
                if ($piece->location !== null && $piece->location->type === HardwareLocationType::Area && $piece->state !== HardwareState::Retired) {
                    $ids[$piece->location->id] = true;
                }
            }
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return array_keys($ids);
    }

    /**
     * The tools of one area and of every area inside it, up to {@see MOST_PAGES} pages.
     *
     * @param  string  $areaId  The area.
     * @return list<PlaceShown>|Refusal
     */
    public function toolsIn(string $areaId): array|Refusal
    {
        $all = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->pool->listTools(areaId: $areaId, cursor: $cursor, limit: self::PAGE_SIZE)->answer();
            if ($page instanceof Refusal) {
                return $page;
            }
            array_push($all, ...array_map(self::shown(...), $page->items));
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return $all;
    }

    /**
     * The first page of the holders of the permission to change an area, added to the request's pool, as
     * {@see stewards()} reads it.
     *
     * @return PendingCall<PermissionHolderList>
     */
    public function askStewards(): PendingCall
    {
        return $this->pool->listPermissionHolders(OperationPermission::of('changeArea'), null, self::PAGE_SIZE);
    }

    /**
     * Who looks after each area: each person who holds the permission `changeArea` asks under a limit to
     * an area, by the area's id, up to {@see MOST_PAGES} pages of holders.
     *
     * @param  ?PendingCall<PermissionHolderList>  $first  The first page, asked ({@see askStewards()}); null to read it here.
     */
    public function stewards(?PendingCall $first = null): AreaStewards|Refusal
    {
        $names = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $pages === 0 && $first !== null ? $first->answer() : $this->pool->listPermissionHolders(OperationPermission::of('changeArea'), $cursor, self::PAGE_SIZE)->answer();
            if ($page instanceof Refusal) {
                return $page;
            }
            foreach ($page->items as $holder) {
                foreach ($holder->limitedTo as $limit) {
                    if ($limit->type === HoldingLimitType::Area) {
                        $names[$limit->recordId][] = $holder->person->name;
                    }
                }
            }
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return new AreaStewards(array_map(static fn (array $named): array => array_values(array_unique($named)), $names));
    }

    /**
     * One tool or area, with the hardware located there.
     *
     * @param  HardwareLocationType  $type  A tool or an area.
     * @param  string  $id  Its id.
     */
    public function read(HardwareLocationType $type, string $id): PlaceShown|Refusal
    {
        return self::getResult($type === HardwareLocationType::Tool ? $this->pool->readTool($id)->answer() : $this->pool->readArea($id)->answer());
    }

    /**
     * Make a tool or an area.
     *
     * @param  HardwareLocationType  $type  A tool or an area.
     * @param  string  $name  Its name.
     * @param  ?string  $areaId  For a tool, the area it belongs to; for an area, the area it goes inside; null for none.
     * @param  ?PostalAddressInput  $address  For an area, its own address; null for none.
     * @param  string  $idempotencyKey  The form's idempotency key.
     * @param  ToolSessionMode|Omitted  $sessionMode  For a tool, how its sessions run (ACC-9); left out for an area.
     * @param  int|Omitted  $sessionSeconds  For a tool, how long a session runs, in seconds; left out for an area.
     */
    public function create(HardwareLocationType $type, string $name, ?string $areaId, ?PostalAddressInput $address, string $idempotencyKey, ToolSessionMode|Omitted $sessionMode = Omitted::Field, int|Omitted $sessionSeconds = Omitted::Field): PlaceShown|Refusal
    {
        return self::getResult($type === HardwareLocationType::Tool
            ? $this->api->createTool(new CreateToolRequest($name, $areaId, $sessionMode, $sessionSeconds), $idempotencyKey)
            : $this->api->createArea(new CreateAreaRequest($name, $areaId, $address), $idempotencyKey));
    }

    /**
     * Change a tool or an area: its name, and a tool's area, or an area's own address and the area it is
     * inside where that changed.
     *
     * @param  HardwareLocationType  $type  A tool or an area.
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @param  string|null|Omitted  $areaId  For a tool, the area it belongs to; for an area, the area it goes inside, left out where it stays; null for none.
     * @param  ?PostalAddressInput  $address  For an area, its own address; null for none.
     * @param  ToolSessionMode|Omitted  $sessionMode  For a tool, how its sessions run (ACC-9); left out for an area.
     * @param  string  $etag  The place's tag as the form sent it (App\Support\Admin\RecordTags::sent()).
     * @param  ToolSessionMode|Omitted  $sessionMode  For a tool, how its sessions run (ACC-9); left out for an area.
     * @param  int|Omitted  $sessionSeconds  For a tool, how long a session runs, in seconds; left out for an area.
     */
    public function changePlace(HardwareLocationType $type, string $id, string $name, string|null|Omitted $areaId, ?PostalAddressInput $address, string $etag, ToolSessionMode|Omitted $sessionMode = Omitted::Field, int|Omitted $sessionSeconds = Omitted::Field): PlaceShown|Refusal
    {
        return self::getResult($type === HardwareLocationType::Tool
            ? $this->api->changeTool($id, new ChangeToolRequest($name, $areaId, $sessionMode, $sessionSeconds), $etag)
            : $this->api->changeArea($id, new ChangeAreaRequest($name, $areaId, $address), $etag));
    }

    /**
     * Take a tool or an area out of service with a reason.
     *
     * @param  HardwareLocationType  $type  A tool or an area.
     * @param  string  $id  Its id.
     * @param  string  $reason  The reason.
     * @param  string  $etag  The place's tag as the form sent it (App\Support\Admin\RecordTags::sent()).
     */
    public function takePlaceOutOfService(HardwareLocationType $type, string $id, string $reason, string $etag): PlaceShown|Refusal
    {
        return self::getResult($type === HardwareLocationType::Tool
            ? $this->api->takeToolOutOfService($id, new TakeToolOutOfServiceRequest($reason), $etag)
            : $this->api->takeAreaOutOfService($id, new TakeAreaOutOfServiceRequest($reason), $etag));
    }

    /**
     * Return a tool or an area to service.
     *
     * @param  HardwareLocationType  $type  A tool or an area.
     * @param  string  $id  Its id.
     * @param  string  $etag  The place's tag as the form sent it (App\Support\Admin\RecordTags::sent()).
     */
    public function returnPlaceToService(HardwareLocationType $type, string $id, string $etag): PlaceShown|Refusal
    {
        return self::getResult($type === HardwareLocationType::Tool ? $this->api->returnToolToService($id, $etag) : $this->api->returnAreaToService($id, $etag));
    }

    /**
     * Retire a tool or an area.
     *
     * @param  HardwareLocationType  $type  A tool or an area.
     * @param  string  $id  Its id.
     * @param  string  $etag  The place's tag as the form sent it (App\Support\Admin\RecordTags::sent()).
     * @param  ?string  $moveTo  For an area, the area that takes what uses it; null for none.
     * @param  bool  $allowDoubleBooking  For an area, whether a coming session moved is saved although the area that takes it is held then.
     */
    public function retirePlace(HardwareLocationType $type, string $id, string $etag, ?string $moveTo = null, bool $allowDoubleBooking = false): PlaceShown|Refusal
    {
        return self::getResult($type === HardwareLocationType::Tool ? $this->api->retireTool($id, $etag) : $this->api->retireArea($id, $etag, $moveTo, $allowDoubleBooking ? true : null));
    }

    /**
     * What deleting an area would move (previewAreaRetirement): whether it asks for the area that takes it,
     * and each part with how many and those the person may read.
     *
     * @param  string  $id  The area's id.
     */
    public function retirementPreview(string $id): AreaRetirementPreview|Refusal
    {
        return $this->pool->previewAreaRetirement($id)->answer();
    }

    /**
     * Set a tool's or an area's line for each age band, sent whole (AGE-4, setToolAgeLines,
     * setAreaAgeLines): a band left out reads alone. It goes with the place's version tag the form was
     * drawn with, so lines changed meanwhile are refused and not overwritten.
     *
     * @param  HardwareLocationType  $type  A tool or an area.
     * @param  string  $id  Its id.
     * @param  list<array{fromAge: int, line: AgeLine}>  $lines  The line for each band, by the age the band starts at.
     * @param  string  $etag  The place's tag as the form sent it (App\Support\Admin\RecordTags::sent()).
     */
    public function setAgeLines(HardwareLocationType $type, string $id, array $lines, string $etag): PlaceShown|Refusal
    {
        if ($type === HardwareLocationType::Tool) {
            return self::getResult($this->api->setToolAgeLines($id, new SetToolAgeLinesRequest(array_map(
                static fn (array $line): SetToolAgeLinesRequestAgeLines => new SetToolAgeLinesRequestAgeLines($line['fromAge'], $line['line']), $lines)), $etag));
        }

        return self::getResult($this->api->setAreaAgeLines($id, new SetAreaAgeLinesRequest(array_map(
            static fn (array $line): SetAreaAgeLinesRequestAgeLines => new SetAreaAgeLinesRequestAgeLines($line['fromAge'], $line['line']), $lines)), $etag));
    }

    /**
     * The operation's id of an act on a type, for the log and a refusal's words: `changeTool`, `retireArea`.
     *
     * @param  string  $verb  The verb: `list`, `read`, `create`, `change`, `retire`, `take…OutOfService` as `takeOutOfService`, `returnToService`, or `set…AgeLines` as `setAgeLines`.
     * @param  HardwareLocationType  $type  A tool or an area.
     */
    public static function operation(string $verb, HardwareLocationType $type): string
    {
        $noun = $type === HardwareLocationType::Tool ? 'Tool' : 'Area';

        return match ($verb) {
            'list' => 'list'.$noun.'s',
            'takeOutOfService' => 'take'.$noun.'OutOfService',
            'returnToService' => 'return'.$noun.'ToService',
            'setAgeLines' => 'set'.$noun.'AgeLines',
            default => $verb.$noun,
        };
    }

    /**
     * An answer as the pages draw it.
     *
     * @param  Tool|AccessArea|Refusal  $result  What the API answered.
     */
    private static function getResult(Tool|AccessArea|Refusal $result): PlaceShown|Refusal
    {
        return $result instanceof Refusal ? $result : self::shown($result);
    }

    /**
     * A tool or an area as the pages draw it.
     *
     * @param  Tool|AccessArea  $record  A tool or an area, as the API answered it.
     */
    private static function shown(Tool|AccessArea $record): PlaceShown
    {
        return $record instanceof Tool ? PlaceShown::ofTool($record) : PlaceShown::ofArea($record);
    }
}
