<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\PortalResponses;
use App\Services\Portal\SigningCodePage;
use App\Services\Portal\TeachingSignatureRequests;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/teaching/{sessionId}/registrations/{registrationId}/signing-code`: one person's code to sign on a
 * class's card (docs/design.md AGR-6, POR-12), which Show code on their row or their sheet opens in the kit's
 * modal, a page of its own with script off: the code kept for them, or one made as the page opens for a person
 * waiting to sign ({@see SigningCodePage}, {@see TeachingSignatureRequests::page()}), with New code
 * ({@see MakeSignatureRequest}), which comes back here, and Close ({@see CloseSigningCode}), which closes it.
 * Whether the person may ask a code is the class's own answer (`yours.mayTakeAttendance`). Every read drops the
 * secret of a code kept past the moment it runs out.
 */
final readonly class ShowSigningCode
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalResponses  $responses  The page when the class cannot be read.
     * @param  SigningCodePage  $page  The page.
     * @param  TeachingSignatureRequests  $signing  The codes kept.
     * @param  UrlGenerator  $urls  The card's routes.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PortalResponses $responses,
        private SigningCodePage $page,
        private TeachingSignatureRequests $signing,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the document asked.
     * @param  string  $sessionId  The class.
     * @param  string  $registrationId  The registration.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the class.
     */
    public function __invoke(Request $request, string $sessionId, string $registrationId): Response
    {
        $this->access->token();
        $this->signing->dropRunOut();
        $session = $this->pool->readSession($sessionId)->answer();
        if ($session instanceof Refusal) {
            return $this->responses->refusedPage($session, 'readSession', SigningCodePage::TITLE);
        }
        $at = ['sessionId' => $sessionId, 'registrationId' => $registrationId];

        return $this->page->page($request, $session, $registrationId,
            fn (string $checkInId): string => $this->urls->route('portal.teaching.signatureRequests', [...$at, 'checkInId' => $checkInId]),
            $this->urls->route('portal.teaching.signingCode.close', ['sessionId' => $sessionId]),
            $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]),
            'layouts.portal', $session->yours?->mayTakeAttendance === true);
    }
}
