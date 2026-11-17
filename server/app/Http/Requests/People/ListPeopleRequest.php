<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;

/**
 * The input of listing people (docs/design.md ADM-1, API-5): words to search for, the filters, the order
 * and the page, each optional, as {@see PersonListFields} reads them.
 */
#[Describes('Words to find in a name or an email address.', field: 'search')]
#[Describes('Only people with a membership of this standing.', field: 'standing')]
#[Describes('Only people with a membership on this plan.', field: 'planId')]
#[Describes('Only people who are, or are not, suspended.', field: 'suspended')]
#[Describes('Only people who have, or have not, a sign-in.', field: 'hasSignIn')]
#[Describes('Only people who have, or have not, an account tied at a chat transport (SLK-2).', field: 'hasChatAccount')]
#[Describes('Only people whose saved payment method is so now: none that can be charged, one that can be charged, or one kept by a payment company whose plugin is closing. It asks the permission to view payment methods for everyone.', field: 'savedMethod')]
#[Describes('The field to sort on. A leading minus sorts from last to first.', field: 'sort')]
final class ListPeopleRequest extends ApiRequest
{
    use PagedRequest;
    use PersonListFields;

    /**
     * The search, the filters, the order, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...$this->listRules(), ...$this->pageRules()];
    }
}
