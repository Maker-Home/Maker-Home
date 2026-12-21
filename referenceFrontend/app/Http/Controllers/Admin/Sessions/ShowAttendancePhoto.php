<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Sessions\RosterPhoto;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/sessions/{sessionId}/attendance/registrations/{registrationId}/photo`: one person's photo on a
 * session's roster on the admin's side, drawn large (docs/design.md POR-12, MEM-13), which a tap on the photo
 * of their row opens in the kit's modal, with Close back to the attendance page ({@see RosterPhoto}). The
 * roster is read as the attendance page reads it, so whoever may read the roster sees the page.
 */
final readonly class ShowAttendancePhoto
{
    /**
     * @param  AdminResponses  $responses  The page when the admin's roles cannot open the roster.
     * @param  CurrentPerson  $person  Who is calling, read first.
     * @param  RosterPhoto  $photo  The page.
     * @param  UrlGenerator  $urls  The attendance page's address.
     */
    public function __construct(
        private AdminResponses $responses,
        private CurrentPerson $person,
        private RosterPhoto $photo,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  string  $sessionId  The session.
     * @param  string  $registrationId  The registration.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the session, or a person with no photo.
     */
    public function __invoke(string $sessionId, string $registrationId): Response
    {
        $unopened = $this->responses->unlessRoleGrants('readSessionNeighbors', RosterPhoto::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $this->person->token();

        return $this->photo->page($sessionId, $registrationId, $this->urls->route('admin.sessions.attendance', ['sessionId' => $sessionId]), 'layouts.admin');
    }
}
