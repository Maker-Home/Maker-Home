<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Badges;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Badges\BadgeEnrollment;
use App\Models\Badges\BadgeEnrollment as BadgeEnrollmentRecord;
use App\Models\People\Person;
use App\Services\Badges\BadgeEnrollments;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List a person's phones enrolled for the badge (docs/design.md POR-5, ACC-18): the Sign-in and security
 * page lists them for the person, and an admin's page for anyone. Each one's name, when it was enrolled,
 * when it was last used and, for one revoked, when; the newest first, revoked ones included. Never a key.
 * A person the caller may not see is refused exactly as an id that names nobody is refused them (SEC-10, R129).
 */
final readonly class ListBadgeEnrollments
{
    /**
     * @param  BadgeEnrollments  $enrollments  The enrollments.
     */
    public function __construct(private BadgeEnrollments $enrollments) {}

    /**
     * One page of the person's enrollments.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return Page<BadgeEnrollment>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        $page = $this->enrollments->page($personId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        $lastUsed = $this->enrollments->lastUsed($page->items);

        return new Page(array_map(static fn (BadgeEnrollmentRecord $enrollment): BadgeEnrollment => BadgeEnrollment::of($enrollment, $lastUsed[$enrollment->id] ?? null), $page->items), $page->nextCursor);
    }
}
