<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Http\Requests\People\ChangeProfileFieldRequest;
use App\Http\Resources\People\ProfileField;
use App\Models\People\ProfileField as ProfileFieldRecord;
use App\Services\People\ProfileFields;
use App\Support\Refusal;

/**
 * Change a field the organization defines (docs/design.md MEM-13, DIR-1): its name, who sees a value of
 * it and whether a member may show their value in the website directory. Who sees a value changes for the values
 * set before as well, so a class wider than the field's is refused while it has values: the people who
 * wrote them chose fewer readers, and the field is retired and a new one made instead. A narrower class
 * goes through. A field no longer offered in the website directory stops showing there at once, the members'
 * choices kept. The choices of a field of a type that has them are replaced whole; a choice taken off stays
 * on each person who has it.
 */
final readonly class ChangeProfileField
{
    /**
     * @param  ProfileFields  $fields  The fields.
     */
    public function __construct(private ProfileFields $fields) {}

    /**
     * Change it.
     *
     * @param  ChangeProfileFieldRequest  $request  What changes.
     * @param  ProfileFieldRecord  $profileFieldKey  The field in use the path names.
     * @return ProfileField|Refusal A refusal with code `invalidArgument` naming `inWebsiteDirectory` for a field only
     *                              admins see that would be offered in the website directory, and naming
     *                              `visibility` for a wider class while the field has values, and naming
     *                              `choices`, or the one choice at fault, for choices of a field of a type
     *                              without them or not fit.
     */
    public function __invoke(ChangeProfileFieldRequest $request, ProfileFieldRecord $profileFieldKey): ProfileField|Refusal
    {
        $field = $this->fields->change($profileFieldKey, $request->change());

        return $field instanceof Refusal ? $field : ProfileField::of($field, $this->fields->valueCount($field));
    }
}
