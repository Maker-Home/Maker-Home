<?php

declare(strict_types=1);

namespace App\Support\Admin\Roles;

use App\ApiClient\HoldingLimitType;
use App\ApiClient\RoleGrantLimit;
use App\Support\Admin\PlaceShown;

/**
 * The records a holding of a role can be limited to, as the API answered them for this page
 * (docs/design.md PRM-5): the areas drawn as their tree, the programs and the mailing lists, each null where
 * it was not read or its read was refused. The forms offer them as the choices of Reaches, and the lists
 * of holdings name a holding's limit from them (App\Services\Admin\RoleLimitChoices).
 */
final readonly class LimitChoices
{
    /**
     * @param  ?list<array{area: PlaceShown, depth: int}>  $areas  The areas, each with how deep it is drawn; null where they were not read.
     * @param  ?array<string, string>  $programs  Each program's name by its id; null where they were not read.
     * @param  ?array<string, string>  $lists  Each mailing list's name by its id; null where they were not read.
     */
    public function __construct(
        public ?array $areas,
        public ?array $programs,
        public ?array $lists,
    ) {}

    /**
     * The name of the record a limit names, where it is among those read; null where it is not.
     *
     * @param  RoleGrantLimit  $limit  The limit.
     */
    public function nameOf(RoleGrantLimit $limit): ?string
    {
        return match ($limit->type) {
            HoldingLimitType::Area => $this->areaName($limit->recordId),
            HoldingLimitType::Program => $this->programs[$limit->recordId] ?? null,
            HoldingLimitType::MailingList => $this->lists[$limit->recordId] ?? null,
            default => null,
        };
    }

    /**
     * The name of one of the areas read; null where it is not among them.
     *
     * @param  string  $id  The area's id.
     */
    private function areaName(string $id): ?string
    {
        foreach ($this->areas ?? [] as $row) {
            if ($row['area']->id === $id) {
                return $row['area']->name;
            }
        }

        return null;
    }
}
