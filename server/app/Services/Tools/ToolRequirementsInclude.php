<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Tools\ToolInclude;
use App\Http\Resources\Areas\AreaRequirement;
use App\Models\Tools\Tool;
use App\Services\Places\PlaceResources;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * What a tool requires, as an include of its read (API-25, ACC-30): the first page of the list of the agreements
 * and the ID check a person must have to use it: what its area lists,
 * then what each area above lists, the nearest first; a tool in no area asks what every area at the top that is
 * not retired lists. Each agreement and the ID check once, each naming the area it comes from. Fifty to a page,
 * which listToolRequirements goes on from. Both build their page here, so a page and its cursor are the same
 * wherever they are read.
 */
final readonly class ToolRequirementsInclude implements RecordInclude
{
    /** The most statements a page is read in: the tool's chain in two, then four at most ({@see PlaceResources}). */
    private const int STATEMENTS = 6;

    /**
     * @param  PlaceResources  $resources  What a person must have to use the tool.
     * @param  CursorPager  $pager  Pages the requirements.
     */
    public function __construct(
        private PlaceResources $resources,
        private CursorPager $pager,
    ) {}

    /**
     * One page of what the tool requires, in order.
     *
     * @return Page<AreaRequirement>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Tool $tool, PageRequest $page): Page|Refusal
    {
        // Each agreement and the ID check is asked once, so its document's id, or its type, keys it.
        return $this->pager->slice($this->resources->toolRequirements($tool), $page, static fn (AreaRequirement $one): string => $one->document?->id->value ?? $one->type->value, boundTo: 'toolRequirements:'.$tool->public_id);
    }

    /**
     * Its name: requirements.
     */
    #[\Override]
    public function name(): ToolInclude
    {
        return ToolInclude::Requirements;
    }

    /**
     * The list's own permission, the read's: good standing gives it, beside a role.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::AccessToolView];
    }

    /**
     * It asks no reauthentication, as the list asks none.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return Reauthentication::None;
    }

    /**
     * The list's own scopes.
     *
     * @return non-empty-list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [TokenScope::Everything];
    }

    /**
     * None: a tool is no person's record.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The statements that read the tool's chain and what it requires.
     */
    #[\Override]
    public function statements(): int
    {
        return self::STATEMENTS;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listToolRequirements';
    }

    /**
     * Fifty, the list's own default page.
     */
    #[\Override]
    public function size(): int
    {
        return PageRequest::DEFAULT_LIMIT;
    }

    /**
     * None: it is a list.
     */
    #[\Override]
    public function resource(): ?string
    {
        return null;
    }

    /**
     * The first page of what the tool requires, with the list's total.
     *
     * @param  object  $record  The tool, a {@see Tool}.
     * @return Page<AreaRequirement>|Refusal
     *
     * @throws \LogicException When the record is not a tool.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Tool) {
            throw new \LogicException('The requirements are an include of a tool.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
