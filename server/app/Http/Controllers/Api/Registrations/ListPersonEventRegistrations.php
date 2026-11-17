<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Registrations\RegistrationList;
use App\Models\People\Person;
use App\Services\Registrations\RegistrationAnswers;
use App\Services\Registrations\RegistrationReader;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationFilter;

/**
 * List a person's registrations for events (docs/design.md POR-8): every one, canceled ones included, the
 * oldest first, with where each stands. A person reads their own, a guardian their child's, and an adult
 * on a family account those of everyone on it (PRM-15, D142); a person the caller may not be given is
 * answered not found, as an id that names nobody (R129).
 */
final readonly class ListPersonEventRegistrations
{
    /**
     * @param  RegistrationReader  $reader  The registrations.
     * @param  RegistrationAnswers  $answers  The answer for each.
     */
    public function __construct(
        private RegistrationReader $reader,
        private RegistrationAnswers $answers,
    ) {}

    /**
     * One page of the person's registrations.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return RegistrationList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): RegistrationList|Refusal
    {
        $page = $this->reader->page(new RegistrationFilter(personKey: $personId->id), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new RegistrationList($this->answers->registrations($page->items), $page->nextCursor);
    }
}
