<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\SignIn\PersonalTokenScope;
use App\Http\Resources\SignIn\PersonalTokenScopeList;
use App\Models\People\Person;
use App\Services\Contract\DeclaredTypes;
use App\Services\SignIn\PersonalTokenScopes;
use App\Support\Api\SectionPager;
use App\Support\Refusal;

/**
 * List what a person may choose for a personal token as they make it (docs/design.md API-18, API-24):
 * everything they can do, then each entry of the choice, reading or changing an area and the admin work, each
 * with whether the person could use it now, so a form offers only what making the token would take.
 */
final readonly class ListPersonalTokenScopes
{
    /**
     * @param  PersonalTokenScopes  $scopes  What the person may choose.
     * @param  DeclaredTypes  $types  Reads each value's meaning.
     * @param  SectionPager  $pager  Pages the list.
     */
    public function __construct(
        private PersonalTokenScopes $scopes,
        private DeclaredTypes $types,
        private SectionPager $pager,
    ) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named, whom the caller reaches.
     * @return PersonalTokenScopeList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): PersonalTokenScopeList|Refusal
    {
        $usable = $this->scopes->usable($personId);
        $rows = array_map(fn (TokenScope $scope): PersonalTokenScope => new PersonalTokenScope(
            $scope,
            $scope->area(),
            $scope->changes(),
            $usable[$scope->value] ?? false,
            $this->types->meaning(new \ReflectionEnumBackedCase(TokenScope::class, $scope->name)) ?? '',
        ), [TokenScope::Everything, ...PersonalTokenScopes::entries()]);
        $page = $this->pager->page([$rows], $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        /** @var list<PersonalTokenScope> $items */
        $items = $page->items;

        return new PersonalTokenScopeList($items, $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
