<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\ApiClient\Reference;
use App\ApiClient\Session;
use App\Support\Admin\FormFaults;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Session\Session as SessionStore;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The forms of a roster's marks of completion, for any page that takes attendance: Did not complete, with its
 * note ({@see self::notCompletedPage()}), and Mark completed for a class whose program grants more than one
 * certification (docs/design.md EVT-10, CERT-3): a form's own page, which the roster opens in its modal,
 * naming the person, with a box for each certification the class grants, every one ticked to start with,
 * and Mark completed, which sends the ones ticked ({@see RosterActions::complete()}) with the version tag of
 * the person's row of the roster ({@see RecordTags}). A refused form is drawn again with the server's words
 * and the boxes as they were sent.
 */
final readonly class RosterCompletion
{
    /** The form's title, and the words of its button. */
    public const string TITLE = 'Mark completed';

    /** The title of the form of Did not complete. */
    public const string NOT_COMPLETED_TITLE = 'Did not complete';

    /** The most characters the note takes, as the server takes it. */
    public const int LONGEST_NOTE = 1000;

    /**
     * @param  RosterReader  $roster  The person, as the roster lists them.
     * @param  SessionStore  $sessionStore  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private RosterReader $roster,
        private SessionStore $sessionStore,
        private Factory $views,
    ) {}

    /**
     * The form's page.
     *
     * @param  Request  $request  The page's request, with what the last sending of its form left.
     * @param  Session  $session  The class, as the page's read answers it.
     * @param  string  $registrationId  The registration.
     * @param  string  $action  Where the form is sent.
     * @param  string  $back  The roster, which Cancel leads back to.
     * @param  string  $layout  The layout the page is drawn in: `layouts.portal` or `layouts.admin`.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the class.
     */
    public function page(Request $request, Session $session, string $registrationId, string $action, string $back, string $layout): Response
    {
        $registrant = $this->roster->registrant($session->id, $registrationId);
        $readRefused = $registrant instanceof ShownRefusal ? $registrant : null;
        if ($registrant === null) {
            throw new NotFoundHttpException('The class has no such registration.');
        }
        $faults = FormFaults::fromSession($this->sessionStore);
        $form = RosterActions::form('completion', $registrationId);
        $refusal = $faults->refusalFor($form);
        $certifications = $session->grantedCertifications ?? [];

        return new Response($this->views->make('sessions.completion', [
            'layout' => $layout,
            'title' => self::TITLE,
            'name' => $registrant instanceof ShownRefusal ? null : $registrant->person->name,
            'readRefused' => $readRefused,
            'certifications' => $certifications,
            'ticked' => array_map(static fn (Reference $certification): string => $certification->id, $certifications),
            'field' => RosterActions::CERTIFICATIONS,
            'action' => $action,
            'back' => $back,
            'refusal' => $refusal,
            'etag' => RecordTags::forForm($request, $form, $registrant instanceof ShownRefusal ? null : $registrant->etag),
        ])->render());
    }

    /**
     * The page of Did not complete (EVT-10): the person's name and the note for whoever teaches them next,
     * required, sent with the version tag of the person's row of the roster ({@see RosterActions::notComplete()}).
     * A refused form is drawn again with the server's words and the note as it was typed.
     *
     * @param  Request  $request  The page's request, with what the last sending of its form left.
     * @param  string  $sessionId  The class.
     * @param  string  $registrationId  The registration.
     * @param  string  $action  Where the form is sent.
     * @param  string  $back  The roster, which Cancel leads back to.
     * @param  string  $layout  The layout the page is drawn in: `layouts.portal` or `layouts.admin`.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the class.
     */
    public function notCompletedPage(Request $request, string $sessionId, string $registrationId, string $action, string $back, string $layout): Response
    {
        $registrant = $this->roster->registrant($sessionId, $registrationId);
        $readRefused = $registrant instanceof ShownRefusal ? $registrant : null;
        if ($registrant === null) {
            throw new NotFoundHttpException('The class has no such registration.');
        }
        $form = RosterActions::form('notCompleted', $registrationId);
        $refusal = FormFaults::fromSession($this->sessionStore)->refusalFor($form);
        $old = $this->sessionStore->get('_old_input');
        $typed = $refusal !== null && is_array($old) && is_string($old[RosterActions::NOTE] ?? null) ? $old[RosterActions::NOTE] : '';

        return new Response($this->views->make('sessions.notCompleted', [
            'layout' => $layout,
            'title' => self::NOT_COMPLETED_TITLE,
            'name' => $registrant instanceof ShownRefusal ? null : $registrant->person->name,
            'readRefused' => $readRefused,
            'field' => RosterActions::NOTE,
            'longest' => self::LONGEST_NOTE,
            'typed' => $typed,
            'action' => $action,
            'back' => $back,
            'refusal' => $refusal,
            'etag' => RecordTags::forForm($request, $form, $registrant instanceof ShownRefusal ? null : $registrant->etag),
        ])->render());
    }
}
