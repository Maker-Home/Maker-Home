<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\AccessArea;
use App\ApiClient\ApiClient;
use App\ApiClient\ChangeAreaRequest;
use App\ApiClient\ChangeToolRequest;
use App\ApiClient\CreateAreaRequest;
use App\ApiClient\CreateToolRequest;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\Refusal;
use App\ApiClient\Shop;
use App\ApiClient\TakeAreaOutOfServiceRequest;
use App\ApiClient\TakeToolOutOfServiceRequest;
use App\ApiClient\Tool;
use App\Support\Admin\PlaceShown;

/**
 * The tools and areas through the API, by type (docs/design.md ACC-29, ACC-12): the one place the pages
 * of tools and of areas call their operations, each answer turned into what the pages draw
 * ({@see PlaceShown}), and the lists of shops, tools and areas the forms offer as choices.
 */
final readonly class Places
{
    /** The most pages a list of choices reads. */
    public const int MOST_PAGES = 5;

    /** The records on one page of a list of choices. */
    private const int PAGE_SIZE = 200;

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * One page of the tools or the areas, by name.
     *
     * @param  HardwareLocationType  $type  Tools or areas.
     * @param  ?string  $cursor  The page's cursor; null for the first.
     * @return array{items: list<PlaceShown>, nextCursor: ?string}|Refusal
     */
    public function page(HardwareLocationType $type, ?string $cursor): array|Refusal
    {
        $page = $type === HardwareLocationType::Tool ? $this->api->listTools(cursor: $cursor) : $this->api->listAreas(cursor: $cursor);
        if ($page instanceof Refusal) {
            return $page;
        }

        return ['items' => array_map(self::shown(...), $page->items), 'nextCursor' => $page->nextCursor];
    }

    /**
     * Every tool or area the person may see, up to {@see MOST_PAGES} pages, for a form's choices.
     *
     * @param  HardwareLocationType  $type  Tools or areas.
     * @return list<PlaceShown>|Refusal
     */
    public function all(HardwareLocationType $type): array|Refusal
    {
        $all = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $type === HardwareLocationType::Tool ? $this->api->listTools(cursor: $cursor, limit: self::PAGE_SIZE) : $this->api->listAreas(cursor: $cursor, limit: self::PAGE_SIZE);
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
     * Every shop the person may see, up to {@see MOST_PAGES} pages, for a form's choices.
     *
     * @return list<Shop>|Refusal
     */
    public function shops(): array|Refusal
    {
        $all = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->api->listShops(cursor: $cursor, limit: self::PAGE_SIZE);
            if ($page instanceof Refusal) {
                return $page;
            }
            array_push($all, ...$page->items);
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return $all;
    }

    /**
     * One tool or area, with the hardware located there.
     *
     * @param  HardwareLocationType  $type  A tool or an area.
     * @param  string  $id  Its id.
     */
    public function read(HardwareLocationType $type, string $id): PlaceShown|Refusal
    {
        return self::answered($type === HardwareLocationType::Tool ? $this->api->readTool($id) : $this->api->readArea($id));
    }

    /**
     * Make a tool or an area.
     *
     * @param  HardwareLocationType  $type  A tool or an area.
     * @param  string  $name  Its name.
     * @param  ?string  $shopId  Its shop; null for none.
     * @param  ?string  $areaId  For a tool, the area it stands in; null for none.
     * @param  bool  $outsideDoor  For an area, whether it is an outside door.
     * @param  string  $idempotencyKey  The form's idempotency key.
     */
    public function create(HardwareLocationType $type, string $name, ?string $shopId, ?string $areaId, bool $outsideDoor, string $idempotencyKey): PlaceShown|Refusal
    {
        return self::answered($type === HardwareLocationType::Tool
            ? $this->api->createTool(new CreateToolRequest($name, $shopId, $areaId), $idempotencyKey)
            : $this->api->createArea(new CreateAreaRequest($name, $shopId, $outsideDoor), $idempotencyKey));
    }

    /**
     * Change a tool or an area: its name, its shop, and its area or whether it is an outside door.
     *
     * @param  HardwareLocationType  $type  A tool or an area.
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @param  ?string  $shopId  Its shop; null for none.
     * @param  ?string  $areaId  For a tool, the area it stands in; null for none.
     * @param  bool  $outsideDoor  For an area, whether it is an outside door.
     */
    public function change(HardwareLocationType $type, string $id, string $name, ?string $shopId, ?string $areaId, bool $outsideDoor): PlaceShown|Refusal
    {
        return self::answered($type === HardwareLocationType::Tool
            ? $this->api->changeTool($id, new ChangeToolRequest($name, $shopId, $areaId))
            : $this->api->changeArea($id, new ChangeAreaRequest($name, $shopId, $outsideDoor)));
    }

    /**
     * Take a tool or an area out of service with a reason.
     *
     * @param  HardwareLocationType  $type  A tool or an area.
     * @param  string  $id  Its id.
     * @param  string  $reason  The reason.
     */
    public function takeOutOfService(HardwareLocationType $type, string $id, string $reason): PlaceShown|Refusal
    {
        return self::answered($type === HardwareLocationType::Tool
            ? $this->api->takeToolOutOfService($id, new TakeToolOutOfServiceRequest($reason))
            : $this->api->takeAreaOutOfService($id, new TakeAreaOutOfServiceRequest($reason)));
    }

    /**
     * Return a tool or an area to service.
     *
     * @param  HardwareLocationType  $type  A tool or an area.
     * @param  string  $id  Its id.
     */
    public function returnToService(HardwareLocationType $type, string $id): PlaceShown|Refusal
    {
        return self::answered($type === HardwareLocationType::Tool ? $this->api->returnToolToService($id) : $this->api->returnAreaToService($id));
    }

    /**
     * Retire a tool or an area.
     *
     * @param  HardwareLocationType  $type  A tool or an area.
     * @param  string  $id  Its id.
     */
    public function retire(HardwareLocationType $type, string $id): PlaceShown|Refusal
    {
        return self::answered($type === HardwareLocationType::Tool ? $this->api->retireTool($id) : $this->api->retireArea($id));
    }

    /**
     * The operation's id of an act on a type, for the log and a refusal's words: `changeTool`, `retireArea`.
     *
     * @param  string  $verb  The verb: `list`, `read`, `create`, `change`, `retire`, `take…OutOfService` as `takeOutOfService`, or `returnToService`.
     * @param  HardwareLocationType  $type  A tool or an area.
     */
    public static function operation(string $verb, HardwareLocationType $type): string
    {
        $noun = $type === HardwareLocationType::Tool ? 'Tool' : 'Area';

        return match ($verb) {
            'list' => 'list'.$noun.'s',
            'takeOutOfService' => 'take'.$noun.'OutOfService',
            'returnToService' => 'return'.$noun.'ToService',
            default => $verb.$noun,
        };
    }

    /**
     * An answer as the pages draw it.
     *
     * @param  Tool|AccessArea|Refusal  $answer  What the API answered.
     */
    private static function answered(Tool|AccessArea|Refusal $answer): PlaceShown|Refusal
    {
        return $answer instanceof Refusal ? $answer : self::shown($answer);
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
