<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Http\Requests\People\CreateProfileFieldRequest;
use App\Http\Resources\People\ProfileField;
use App\Services\People\ProfileFields;
use App\Support\Refusal;

/**
 * Make a field the organization defines for people's profiles (docs/design.md MEM-13, DIR-1), with who
 * sees a person's value of it and whether a member may show their value in the website directory. Its key is
 * never used again, the field retired included. A repeat with the same idempotency key is answered with
 * the first answer and makes nothing.
 */
final readonly class CreateProfileField
{
    /**
     * @param  ProfileFields  $fields  The fields.
     */
    public function __construct(private ProfileFields $fields) {}

    /**
     * Make it.
     *
     * @param  CreateProfileFieldRequest  $request  Its facts.
     * @return ProfileField|Refusal A refusal with code `invalidArgument` naming `key` for a key taken already, and naming
     *                              `choices`, or the one choice at fault, for choices missing, refused or not fit.
     */
    public function __invoke(CreateProfileFieldRequest $request): ProfileField|Refusal
    {
        $field = $this->fields->create($request->field());

        return $field instanceof Refusal ? $field : ProfileField::of($field, 0);
    }
}
