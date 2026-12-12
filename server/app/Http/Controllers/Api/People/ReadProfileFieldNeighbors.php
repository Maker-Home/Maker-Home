<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\People\ProfileField;
use App\Services\People\ProfileFieldListVisibility;
use App\Services\People\ProfileFieldPathResolver;
use App\Services\People\ProfileFields;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\RecordKey;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read where a profile field stands in the list of profile fields (docs/design.md ADM-1, MEM-13): the fields
 * before and after it in the list's own order, by key, its place and the total, so that a field's page can
 * step through the list. Each neighbor is named by its key, as the field's path names it, and by its name, as
 * the list's row gives it. The list takes no filter, so the read takes no field.
 *
 * It is read as the list is, by anyone, under the list's one sight: the fields of the class admins keep for
 * their own work are given only to a caller who sees that class of every person or who manages the fields,
 * and to anyone else such a field is never a neighbor, never counted in the place or the total, and asked
 * for by its key is answered as a key that names no field is. A deleted field is in no list and is not
 * found. The list is worked out afresh and nothing is kept.
 */
final readonly class ReadProfileFieldNeighbors
{
    /**
     * @param  ProfileFields  $fields  The list.
     * @param  ProfileFieldListVisibility  $visibility  Whether the caller is given the admins' fields.
     */
    public function __construct(
        private ProfileFields $fields,
        private ProfileFieldListVisibility $visibility,
    ) {}

    /**
     * The field's place.
     *
     * @param  Request  $request  The caller.
     * @param  ProfileField  $profileFieldKey  The field the path named.
     * @return ListNeighbors|Refusal For a field the list does not give the caller, a refusal with code
     *                               `notFound`, as for a key that names no field.
     */
    public function __invoke(Request $request, ProfileField $profileFieldKey): ListNeighbors|Refusal
    {
        $neighbors = $this->fields->neighbors($profileFieldKey, $this->visibility->withAdminFields(Caller::of($request)));
        if ($neighbors === false) {
            return StandardRefusals::notFound();
        }

        return ListNeighbors::of($neighbors->map(static fn (ProfileField $field): ListNeighbor => new ListNeighbor(RecordKey::of($field->key, ProfileFieldPathResolver::KEY_PATTERN), $field->name)));
    }
}
