<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\People\ProfileField;
use App\Http\Resources\People\ProfileFieldList;
use App\Models\People\ProfileField as ProfileFieldRecord;
use App\Services\People\ProfileFieldListVisibility;
use App\Services\People\ProfileFields;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List the fields the organization defines for people's profiles (docs/design.md MEM-13, DIR-1, SEC-10,
 * SEC-11): those in use, by their keys. Anyone may read them, since a field's definition is no person's,
 * but for the fields of the class admins keep for their own work: those are listed only to a caller who
 * sees that class of every person or who manages the fields, so a stranger does not learn what the
 * organization records about its members. A caller who manages the fields is told how many people have a
 * value of each, counted with the page.
 */
final readonly class ListProfileFields
{
    /**
     * @param  ProfileFields  $fields  The fields.
     * @param  ProfileFieldListVisibility  $visibility  Whether the caller is given the admins' fields.
     */
    public function __construct(
        private ProfileFields $fields,
        private ProfileFieldListVisibility $visibility,
    ) {}

    /**
     * One page of the fields.
     *
     * @param  PagedListRequest  $request  The page, and the caller.
     * @return ProfileFieldList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): ProfileFieldList|Refusal
    {
        $page = $this->fields->page($request->page(), $this->visibility->withAdminFields(Caller::of($request)));
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ProfileFieldList(array_map(fn (ProfileFieldRecord $field): ProfileField => ProfileField::of($field, $this->fields->valueCount($field)), $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
