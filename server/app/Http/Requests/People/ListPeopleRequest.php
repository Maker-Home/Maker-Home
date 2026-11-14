<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Memberships\Standing;
use App\Enums\People\PersonSort;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\QueryBoolean;
use App\Support\People\PersonFilter;
use Illuminate\Validation\Rule;

/**
 * The input of listing people (docs/design.md ADM-1, API-5): words to search for, the filters, the order
 * and the page, each optional. Each filter and the order is on a field of a person, whose visibility class
 * {@see asked()} names, so the operation can refuse one the caller may not see.
 */
#[Describes('Words to find in a name or an email address.', field: 'search')]
#[Describes('Only people with a membership of this standing.', field: 'standing')]
#[Describes('Only people with a membership on this plan.', field: 'planId')]
#[Describes('Only people who are, or are not, suspended.', field: 'suspended')]
#[Describes('Only people who have, or have not, a sign-in.', field: 'hasSignIn')]
#[Describes('Only people who have, or have not, an account tied at a chat transport (SLK-2).', field: 'hasChatAccount')]
#[Describes('The field to sort on. A leading minus sorts from last to first.', field: 'sort')]
final class ListPeopleRequest extends ApiRequest
{
    use PagedRequest;

    /** The visibility class of the field each filter is on. */
    private const array FILTER_CLASSES = [
        'search' => VisibilityClass::Name,
        'standing' => VisibilityClass::Account,
        'planId' => VisibilityClass::Account,
        'suspended' => VisibilityClass::Account,
        'hasSignIn' => VisibilityClass::SignIn,
        'hasChatAccount' => VisibilityClass::Profile,
    ];

    /**
     * The search, the filters, the order, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'min:2', 'max:100'],
            'standing' => ['sometimes', Rule::enum(Standing::class)],
            'planId' => ['sometimes', 'string', PlanFields::ID_PATTERN],
            'suspended' => ['sometimes', new QueryBoolean],
            'hasSignIn' => ['sometimes', new QueryBoolean],
            'hasChatAccount' => ['sometimes', new QueryBoolean],
            'sort' => ['sometimes', Rule::enum(PersonSort::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * The visibility class of each field the call filters or sorts on, by the input field that asks.
     *
     * @return array<string, VisibilityClass>
     */
    public function asked(): array
    {
        $asked = [];
        foreach (self::FILTER_CLASSES as $field => $class) {
            if ($this->has($field)) {
                $asked[$field] = $class;
            }
        }
        $sort = $this->sort();
        if ($sort !== null) {
            $asked['sort'] = $sort->visibility();
        }

        return $asked;
    }

    /**
     * The people asked for.
     *
     * @param  bool  $searchesEmail  Whether a word may be found in the address messages go to, which the
     *                               caller may search only where they may see it.
     */
    public function filter(bool $searchesEmail): PersonFilter
    {
        $search = $this->validated('search');
        $standing = $this->validated('standing');
        $planId = $this->validated('planId');
        $words = is_string($search) ? preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) : [];

        return new PersonFilter(
            words: $words === false ? [] : $words,
            searchesEmail: $searchesEmail,
            standing: is_string($standing) ? Standing::from($standing) : null,
            planId: is_string($planId) ? $planId : null,
            suspended: $this->has('suspended') ? $this->boolean('suspended') : null,
            hasSignIn: $this->has('hasSignIn') ? $this->boolean('hasSignIn') : null,
            hasChatAccount: $this->has('hasChatAccount') ? $this->boolean('hasChatAccount') : null,
            sort: $this->sort() ?? PersonSort::Name,
        );
    }

    /**
     * The order asked for, or null for the default.
     */
    private function sort(): ?PersonSort
    {
        $sort = $this->validated('sort');

        return is_string($sort) ? PersonSort::from($sort) : null;
    }
}
