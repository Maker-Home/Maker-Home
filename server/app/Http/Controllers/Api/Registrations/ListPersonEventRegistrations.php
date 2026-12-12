<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\Registrations\ListPersonEventRegistrationsRequest;
use App\Http\Resources\Registrations\RegistrationList;
use App\Models\People\Person;
use App\Services\Registrations\PersonEventRegistrationsInclude;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List a person's registrations for events (docs/design.md POR-8, ADM-2): every one, canceled ones included,
 * by when each was made, the newest first or, asked, the oldest first, with where each stands and when its
 * event starts; or those with one attendance (EVT-21): the person's no-shows, as the no-show policy's
 * ladder names them, or those checked in at a meeting, kept before the page is cut. A person reads their
 * own, a guardian their child's, and an adult on a family account those of everyone on it (PRM-15, D142); a person the caller may not be given is
 * refused exactly as an id that names nobody is refused them (SEC-10, R129). A registration for a class presents the documents its
 * course carries that the caller may read (CNT-7).
 */
final readonly class ListPersonEventRegistrations
{
    /**
     * @param  PersonEventRegistrationsInclude  $registrations  Builds a page, as the include of the person's read does.
     */
    public function __construct(private PersonEventRegistrationsInclude $registrations) {}

    /**
     * One page of the person's registrations.
     *
     * @param  ListPersonEventRegistrationsRequest  $request  The attendance and the order asked for, and the page.
     * @param  Person  $personId  The person the path named.
     * @return RegistrationList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListPersonEventRegistrationsRequest $request, Person $personId): RegistrationList|Refusal
    {
        return $this->registrations->page($personId, $request->page(), Caller::of($request), $request->sort(), $request->attendance());
    }
}
