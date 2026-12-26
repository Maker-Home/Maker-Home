<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of merging two records where either has a sign-in (MEM-14): the record merged
 * into the one in the path, and which of the two keeps its sign-in.
 */
#[Example(['mergedPersonId' => 'Jx4pS9mC', 'keepSignInOfPersonId' => 'Jx4pS9mC'])]
#[Describes('The record that is merged into the one in the path. Both histories are kept.', field: 'mergedPersonId')]
#[Describes('Which of the two records\' sign-ins is kept. Exactly one is.', field: 'keepSignInOfPersonId')]
final class MergePeopleWithSignInRequest extends ApiRequest
{
    /**
     * The record merged and whose sign-in is kept.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'mergedPersonId' => ['required', 'string', PlanFields::ID_PATTERN],
            'keepSignInOfPersonId' => ['required', 'string', PlanFields::ID_PATTERN],
        ];
    }

    /**
     * The public id of the record merged into the one in the path.
     */
    public function mergedPersonId(): string
    {
        return (string) $this->validated('mergedPersonId');
    }

    /**
     * The public id of the record whose sign-in is kept, one of the two.
     */
    public function keepSignInOfPersonId(): string
    {
        return (string) $this->validated('keepSignInOfPersonId');
    }
}
