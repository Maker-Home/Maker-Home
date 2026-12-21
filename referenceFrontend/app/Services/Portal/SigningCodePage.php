<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\Session;
use App\Services\Sessions\RosterReader;
use App\Support\Admin\FormFaults;
use App\Support\Api\ShownRefusal;
use App\Support\Sessions\RosterLine;
use Illuminate\Contracts\Session\Session as SessionStore;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The page of one person's code to sign on a roster (docs/design.md POR-12, AGR-6), which Show code on their row
 * or their sheet opens in the kit's modal, and which is a page of its own with script off: the teaching card's
 * and the admin's attendance page's, each with its own routes and layout. The roster is read for the person
 * (a registration that is not a confirmed one of the session is not found, as one that does not exist), and
 * the code is drawn, or made, as {@see TeachingSignatureRequests::page()} says, for the document the press
 * names in the query ({@see TeachingSignatureRequests::DOCUMENT}).
 */
final readonly class SigningCodePage
{
    /** The page's title, which names the person after it where the roster is read. */
    public const string TITLE = 'Code to sign';

    /**
     * @param  RosterReader  $roster  The roster.
     * @param  TeachingSignatureRequests  $signing  The code.
     * @param  SessionStore  $sessionStore  A refusal of New code.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private RosterReader $roster,
        private TeachingSignatureRequests $signing,
        private SessionStore $sessionStore,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the document asked and what the last press left.
     * @param  Session  $session  The class, as the page's controller read it.
     * @param  string  $registrationId  The registration.
     * @param  \Closure(string): string  $requestAt  Where New code sends, by the person's check-in.
     * @param  string  $close  Where Close sends.
     * @param  string  $back  The roster, where Close of the page's own box leads.
     * @param  string  $layout  The layout of the roster it was opened from.
     * @param  bool  $permitted  Whether the person may take the attendance.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the session.
     */
    public function page(Request $request, Session $session, string $registrationId, \Closure $requestAt, string $close, string $back, string $layout, bool $permitted): Response
    {
        $lines = $this->roster->lines($session->id);
        $line = null;
        foreach (is_array($lines) ? $lines : [] as $candidate) {
            if ($candidate->registrationId === $registrationId) {
                $line = $candidate;
            }
        }
        if ($lines instanceof ShownRefusal) {
            return new Response($this->views->make('portal.teaching.signingCode', [
                'layout' => $layout, 'title' => self::TITLE, 'line' => $session->title, 'back' => $back, 'readRefused' => $lines, 'code' => null, 'name' => '',
            ])->render());
        }
        if (! $line instanceof RosterLine) {
            throw new NotFoundHttpException('The roster has no such registration.');
        }
        $refused = TeachingSignatureRequests::refusalOf(FormFaults::fromSession($this->sessionStore), $registrationId);
        $asked = $request->query->all()[TeachingSignatureRequests::DOCUMENT] ?? null;
        $code = $this->signing->page($request, $session, $lines, $line, is_string($asked) && $asked !== '' ? $asked : null,
            $line->checkInId === null ? '' : $requestAt($line->checkInId), $close, $permitted, $refused);

        return new Response($this->views->make('portal.teaching.signingCode', [
            'layout' => $layout,
            'title' => self::TITLE.' for '.$line->name,
            'line' => $session->title,
            'back' => $back,
            'readRefused' => null,
            'code' => $code,
            'name' => $line->name,
        ])->render());
    }
}
