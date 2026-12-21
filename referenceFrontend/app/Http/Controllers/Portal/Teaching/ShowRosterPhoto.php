<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Admin\CurrentPerson;
use App\Services\Sessions\RosterPhoto;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/teaching/{sessionId}/registrations/{registrationId}/photo`: one person's photo on a class's
 * roster, drawn large (docs/design.md POR-12, MEM-13), which a tap on the photo of their row opens in the
 * kit's modal, with Close back to the teaching card ({@see RosterPhoto}). The roster is read as the card
 * reads it, so whoever may read the roster sees the page.
 */
final readonly class ShowRosterPhoto
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  RosterPhoto  $photo  The page.
     * @param  UrlGenerator  $urls  The teaching card's address.
     */
    public function __construct(
        private CurrentPerson $access,
        private RosterPhoto $photo,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  string  $sessionId  The class.
     * @param  string  $registrationId  The registration.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the class, or a person with no photo.
     */
    public function __invoke(string $sessionId, string $registrationId): Response
    {
        $this->access->token();

        return $this->photo->page($sessionId, $registrationId, $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]), 'layouts.portal');
    }
}
