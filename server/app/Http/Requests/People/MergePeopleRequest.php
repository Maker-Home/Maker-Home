<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\Describes;

/**
 * The input of merging two records where neither has a sign-in (docs/design.md MEM-14): the record
 * merged into the one in the path. Whether it exists is the operation's to answer, with
 * `unknownReference`.
 */
#[Describes('The record that is merged into the one in the path. Both histories are kept.', field: 'mergedPersonId')]
final class MergePeopleRequest extends ApiRequest
{
    /**
     * The record merged.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['mergedPersonId' => ['required', 'string', PlanFields::ID_PATTERN]];
    }

    /**
     * The public id of the record merged into the one in the path.
     */
    public function mergedPersonId(): string
    {
        return (string) $this->validated('mergedPersonId');
    }
}
