<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\ApiClient\CalendarEvent;
use App\ApiClient\CertificationSummary;
use App\Support\Admin\FormFaults;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Mark completed for a class whose course grants more than one certification (docs/design.md EVT-10,
 * CERT-3), for any page that takes attendance: a form's own page, which the roster opens in its modal,
 * naming the person, with a box for each certification the class grants, every one ticked to start with,
 * and Mark completed, which sends the ones ticked ({@see RosterActions::complete()}) with the version tag of
 * the person's row of the roster ({@see RecordTags}). A refused form is drawn again with the server's words
 * and the boxes as they were sent.
 */
final readonly class RosterCompletion
{
    /** The form's title, and the words of its button. */
    public const string TITLE = 'Mark completed';

    /**
     * @param  RosterReader  $roster  The person, as the roster lists them.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private RosterReader $roster,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The form's page.
     *
     * @param  Request  $request  The page's request, with what the last sending of its form left.
     * @param  CalendarEvent  $event  The class, as the page's read answers it.
     * @param  string  $registrationId  The registration.
     * @param  string  $action  Where the form is sent.
     * @param  string  $back  The roster, which Cancel leads back to.
     * @param  string  $layout  The layout the page is drawn in: `layouts.portal` or `layouts.admin`.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the class.
     */
    public function page(Request $request, CalendarEvent $event, string $registrationId, string $action, string $back, string $layout): Response
    {
        $registrant = $this->roster->registrant($event->id, $registrationId);
        $readRefused = $registrant instanceof ShownRefusal ? $registrant : null;
        if ($registrant === null) {
            throw new NotFoundHttpException('The class has no such registration.');
        }
        $faults = FormFaults::fromSession($this->session);
        $form = RosterActions::form('completion', $registrationId);
        $refusal = $faults->refusalFor($form);
        $certifications = $event->grantedCertifications ?? [];

        return new Response($this->views->make('events.completion', [
            'layout' => $layout,
            'title' => self::TITLE,
            'name' => $registrant instanceof ShownRefusal ? null : $registrant->person->name,
            'readRefused' => $readRefused,
            'certifications' => $certifications,
            'ticked' => array_map(static fn (CertificationSummary $certification): string => $certification->id, $certifications),
            'field' => RosterActions::CERTIFICATIONS,
            'action' => $action,
            'back' => $back,
            'refusal' => $refusal,
            'etag' => RecordTags::forForm($request, $form, $registrant instanceof ShownRefusal ? null : $registrant->etag),
        ])->render());
    }
}
