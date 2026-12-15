<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\People\PersonSort;
use App\Enums\People\SavedMethodFilter;
use App\Http\Requests\Memberships\PlanFields;
use App\Http\Requests\Programs\ProgramFields;
use App\Services\People\PersonProgramFilters;
use App\Support\Contract\QueryBoolean;
use App\Support\People\PersonFilter;
use Illuminate\Validation\Rule;

/**
 * The fields that say which people a list of them keeps and in what order (docs/design.md ADM-1, API-5):
 * words to search for, the filters and the order, each optional, as a list of people and a person's
 * place in it both read them. Each filter and the order is on a field of a person, whose visibility class
 * {@see asked()} names, so the operation can refuse one the caller may not see; a filter on what no
 * visibility class shows names the permission it asks for everyone ({@see permissionsAsked()}). Each of the
 * three filters on a program names a program of its own (EVT-1, {@see PersonProgramFilters}).
 */
trait PersonListFields
{
    /**
     * The visibility class of the private field each filter is on. The search, and who registered for a class
     * of a program, are on no private field: whoever reads the list may ask them.
     */
    private const array FILTER_CLASSES = [
        'status' => VisibilityClass::Account,
        'firstTermWaits' => VisibilityClass::Account,
        'planId' => VisibilityClass::Account,
        'suspended' => VisibilityClass::Account,
        'hasSignIn' => VisibilityClass::Private,
    ];

    /** The permission each filter asks for everyone, where it is on what no visibility class shows. */
    private const array FILTER_PERMISSIONS = [
        'savedMethod' => Permission::MoneyPaymentMethodView,
        'holdsCertificationsToEnter' => Permission::CertificationsCertificationHoldingView,
        'hasComingRegistration' => Permission::EventsRegistrationView,
    ];

    /**
     * The rules of the search, the filters and the order.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'min:2', 'max:100'],
            'status' => ['sometimes', Rule::enum(MembershipStatus::class)],
            'firstTermWaits' => ['sometimes', new QueryBoolean],
            'planId' => ['sometimes', 'string', PlanFields::ID_PATTERN],
            'suspended' => ['sometimes', new QueryBoolean],
            'hasSignIn' => ['sometimes', new QueryBoolean],
            'savedMethod' => ['sometimes', Rule::enum(SavedMethodFilter::class)],
            'holdsCertificationsToEnter' => ['sometimes', new QueryBoolean],
            'sort' => ['sometimes', Rule::enum(PersonSort::class)],
            PersonProgramFilters::REGISTERED_FOR => ['sometimes', 'string', ProgramFields::ID_PATTERN],
            PersonProgramFilters::COMPLETED => ['sometimes', 'string', ProgramFields::ID_PATTERN],
            PersonProgramFilters::NOT_COMPLETED => ['sometimes', 'string', ProgramFields::ID_PATTERN],
            'hasComingRegistration' => ['sometimes', new QueryBoolean],
        ];
    }

    /**
     * The programs the three filters on a program name, each by its public id and by its field; null where
     * one was not named.
     *
     * @return array<string, ?string>
     */
    public function programIds(): array
    {
        $ids = [];
        foreach (PersonProgramFilters::FIELDS as $field) {
            $id = $this->validated($field);
            $ids[$field] = is_string($id) ? $id : null;
        }

        return $ids;
    }

    /**
     * The visibility class of each private field the call filters or sorts on, by the input field that asks.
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
        $sorted = $this->sort()?->visibility();
        if ($sorted !== null) {
            $asked['sort'] = $sorted;
        }

        return $asked;
    }

    /**
     * The permission each filter the call asks for needs for everyone, where it is on what no visibility
     * class shows.
     *
     * @return list<Permission>
     */
    public function permissionsAsked(): array
    {
        $asked = [];
        foreach (self::FILTER_PERMISSIONS as $field => $permission) {
            if ($this->has($field)) {
                $asked[] = $permission;
            }
        }

        return $asked;
    }

    /**
     * The people asked for.
     *
     * @param  bool  $searchesProfile  Whether a word may be found in the legal name and the address messages
     *                                 go to, which the caller may search only where they may see them.
     */
    public function filter(bool $searchesProfile): PersonFilter
    {
        $search = $this->validated('search');
        $status = $this->validated('status');
        $planId = $this->validated('planId');
        $savedMethod = $this->validated('savedMethod');
        $words = is_string($search) ? preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) : [];

        return new PersonFilter(
            words: $words === false ? [] : $words,
            searchesProfile: $searchesProfile,
            status: is_string($status) ? MembershipStatus::from($status) : null,
            planId: is_string($planId) ? $planId : null,
            suspended: $this->has('suspended') ? $this->boolean('suspended') : null,
            hasSignIn: $this->has('hasSignIn') ? $this->boolean('hasSignIn') : null,
            sort: $this->sort() ?? PersonSort::DisplayName,
            savedMethod: is_string($savedMethod) ? SavedMethodFilter::from($savedMethod) : null,
            holdsCertificationsToEnter: $this->has('holdsCertificationsToEnter') ? $this->boolean('holdsCertificationsToEnter') : null,
            hasComingRegistration: $this->has('hasComingRegistration') ? $this->boolean('hasComingRegistration') : null,
            firstTermWaits: $this->has('firstTermWaits') ? $this->boolean('firstTermWaits') : null,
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
