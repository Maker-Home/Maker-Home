<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Memberships\Standing;
use App\Enums\People\PersonSort;
use App\Enums\People\SavedMethodFilter;
use App\Http\Requests\Courses\CourseFields;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\QueryBoolean;
use App\Support\People\PersonFilter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The fields that say which people a list of them keeps and in what order (docs/design.md ADM-1, API-5):
 * words to search for, the filters and the order, each optional, as a list of people and a person's
 * place in it both read them. Each filter and the order is on a field of a person, whose visibility class
 * {@see asked()} names, so the operation can refuse one the caller may not see; a filter on what no
 * visibility class shows names the permission it asks for everyone ({@see permissionsAsked()}). A course
 * named keeps to its people, and whether they completed it is asked only with it (EVT-1).
 */
trait PersonListFields
{
    /** The visibility class of the field each filter is on. */
    private const array FILTER_CLASSES = [
        'search' => VisibilityClass::Name,
        'standing' => VisibilityClass::Account,
        'planId' => VisibilityClass::Account,
        'suspended' => VisibilityClass::Account,
        'hasSignIn' => VisibilityClass::SignIn,
        'hasChatAccount' => VisibilityClass::Profile,
        // A course keeps to its people, whom an instructor sees by name.
        'course' => VisibilityClass::Name,
    ];

    /** The permission each filter asks for everyone, where it is on what no visibility class shows. */
    private const array FILTER_PERMISSIONS = [
        'savedMethod' => Permission::MoneyPaymentMethodView,
        'holdsCertificationsToEnter' => Permission::CertificationsHoldingView,
        'hasComingRegistration' => Permission::EventsRegistrationViewAll,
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
            'standing' => ['sometimes', Rule::enum(Standing::class)],
            'planId' => ['sometimes', 'string', PlanFields::ID_PATTERN],
            'suspended' => ['sometimes', new QueryBoolean],
            'hasSignIn' => ['sometimes', new QueryBoolean],
            'hasChatAccount' => ['sometimes', new QueryBoolean],
            'savedMethod' => ['sometimes', Rule::enum(SavedMethodFilter::class)],
            'holdsCertificationsToEnter' => ['sometimes', new QueryBoolean],
            'sort' => ['sometimes', Rule::enum(PersonSort::class)],
            'course' => ['sometimes', 'string', CourseFields::ID_PATTERN],
            'courseCompleted' => ['sometimes', new QueryBoolean],
            'hasComingRegistration' => ['sometimes', new QueryBoolean],
        ];
    }

    /**
     * The check the rules cannot state: whether the people completed a course is asked only of a course named.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        $alone = $this->has('courseCompleted') && ! $this->has('course');

        return [
            'courseCompleted' => static function (Validator $validator) use ($alone): void {
                if ($alone) {
                    $validator->errors()->add('courseCompleted', 'It is asked with course.');
                }
            },
        ];
    }

    /**
     * The course whose people are asked for, by its public id; null where none was named.
     */
    public function courseId(): ?string
    {
        $course = $this->validated('course');

        return is_string($course) ? $course : null;
    }

    /**
     * Whether the people asked for have completed that course; null where it was not asked.
     */
    public function courseCompleted(): ?bool
    {
        return $this->has('courseCompleted') ? $this->boolean('courseCompleted') : null;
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
        $standing = $this->validated('standing');
        $planId = $this->validated('planId');
        $savedMethod = $this->validated('savedMethod');
        $words = is_string($search) ? preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) : [];

        return new PersonFilter(
            words: $words === false ? [] : $words,
            searchesProfile: $searchesProfile,
            standing: is_string($standing) ? Standing::from($standing) : null,
            planId: is_string($planId) ? $planId : null,
            suspended: $this->has('suspended') ? $this->boolean('suspended') : null,
            hasSignIn: $this->has('hasSignIn') ? $this->boolean('hasSignIn') : null,
            hasChatAccount: $this->has('hasChatAccount') ? $this->boolean('hasChatAccount') : null,
            sort: $this->sort() ?? PersonSort::DisplayName,
            savedMethod: is_string($savedMethod) ? SavedMethodFilter::from($savedMethod) : null,
            holdsCertificationsToEnter: $this->has('holdsCertificationsToEnter') ? $this->boolean('holdsCertificationsToEnter') : null,
            hasComingRegistration: $this->has('hasComingRegistration') ? $this->boolean('hasComingRegistration') : null,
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
