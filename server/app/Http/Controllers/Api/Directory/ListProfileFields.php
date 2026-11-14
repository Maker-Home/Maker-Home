<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Directory;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Directory\ProfileField;
use App\Http\Resources\Directory\ProfileFieldList;
use App\Services\People\ProfileFields;
use App\Support\Refusal;

/**
 * List the fields the organization defines for people's profiles (docs/design.md MEM-13, DIR-1): those in
 * use, by their keys. Anyone may read them, since a field's definition is no person's.
 */
final readonly class ListProfileFields
{
    /**
     * @param  ProfileFields  $fields  The fields.
     */
    public function __construct(private ProfileFields $fields) {}

    /**
     * One page of the fields.
     *
     * @param  PagedListRequest  $request  The page.
     * @return ProfileFieldList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): ProfileFieldList|Refusal
    {
        $page = $this->fields->page($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ProfileFieldList(array_map(ProfileField::of(...), $page->items), $page->nextCursor);
    }
}
