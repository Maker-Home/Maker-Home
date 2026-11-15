<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of a person's place in a list of people (docs/design.md ADM-1, R526): the list's own words to
 * search for, filters and order, each optional, as {@see PersonListFields} reads them, and no page.
 */
#[Describes('Words to find in a name or an email address.', field: 'search')]
#[Describes('Only people with a membership of this standing.', field: 'standing')]
#[Describes('Only people with a membership on this plan.', field: 'planId')]
#[Describes('Only people who are, or are not, suspended.', field: 'suspended')]
#[Describes('Only people who have, or have not, a sign-in.', field: 'hasSignIn')]
#[Describes('Only people who have, or have not, an account tied at a chat transport (SLK-2).', field: 'hasChatAccount')]
#[Describes('The field to sort on. A leading minus sorts from last to first.', field: 'sort')]
final class ReadPersonNeighborsRequest extends ApiRequest
{
    use PersonListFields;

    /**
     * The list's search, filters and order.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->listRules();
    }
}
