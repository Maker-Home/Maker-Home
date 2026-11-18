<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\ApiClient\CalendarEvent;
use App\ApiClient\IdentityDocumentType;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The ID check step of a class's roster (docs/design.md CERT-15, MEM-18, MEM-13), for any page that takes
 * attendance: a form's own page, which the roster opens in its modal, naming the person. Check ID holds
 * the document type, a choice among the server's values, and the orientation photo, taken or chosen as
 * the person's own photo is and not required, offered only for a person with no orientation photo unless the caller
 * may replace one, and Save ({@see RosterActions::checkIdentity()}). Photo
 * is the same page with the photo's field alone ({@see RosterActions::setOrientationPhoto()}). A refused
 * form is drawn again with the server's words, the document type as it was sent.
 */
final readonly class RosterIdentityCheck
{
    /** The title of Check ID. */
    public const string CHECK_TITLE = 'Check ID';

    /** The title of Photo, the form with the photo alone. */
    public const string PHOTO_TITLE = 'Orientation photo';

    /**
     * @param  RosterReader  $roster  The person, as the roster lists them.
     * @param  Session  $session  What the last form left.
     * @param  IdempotencyKeys  $keys  The key Check ID carries.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private RosterReader $roster,
        private Session $session,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The form's page.
     *
     * @param  Request  $request  The request, for the key Check ID carries.
     * @param  CalendarEvent  $event  The class, as the page's read answers it.
     * @param  string  $registrationId  The registration.
     * @param  bool  $photoAlone  Whether it is Photo, the form with the photo alone, rather than Check ID.
     * @param  string  $action  Where the form is sent.
     * @param  string  $back  The roster, which Cancel leads back to.
     * @param  string  $layout  The layout the page is drawn in: `layouts.portal` or `layouts.admin`.
     * @param  bool  $mayReplacePhoto  Whether the caller may replace a photo the person has; where not, Check ID offers the
     *                                 photo's field only for a person with no orientation photo.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the class, or a class with no ID check step.
     */
    public function page(Request $request, CalendarEvent $event, string $registrationId, bool $photoAlone, string $action, string $back, string $layout, bool $mayReplacePhoto = false): Response
    {
        $registrant = $this->roster->registrant($event->id, $registrationId);
        if ($registrant === null || (! $registrant instanceof ShownRefusal && $registrant->identityCheck === null)) {
            throw new NotFoundHttpException('The class has no such registration with an ID check step.');
        }
        $form = RosterActions::form($photoAlone ? 'orientationPhoto' : 'identityCheck', $registrationId);
        $faults = FormFaults::fromSession($this->session);

        return new Response($this->views->make('events.identityCheck', [
            'layout' => $layout,
            'title' => $photoAlone ? self::PHOTO_TITLE : self::CHECK_TITLE,
            'photoAlone' => $photoAlone,
            'offersPhoto' => $photoAlone || $registrant instanceof ShownRefusal || $registrant->identityCheck->hasOrientationPhoto !== true || $mayReplacePhoto,
            'name' => $registrant instanceof ShownRefusal ? null : $registrant->person->name,
            'readRefused' => $registrant instanceof ShownRefusal ? $registrant : null,
            'key' => $photoAlone ? null : $this->keys->forForm($request, $form),
            'types' => self::documentTypes(),
            'typeField' => RosterActions::DOCUMENT_TYPE,
            'photoField' => RosterActions::PHOTO,
            'action' => $action,
            'back' => $back,
            'refusal' => $faults->refusalFor($form),
        ])->render());
    }

    /**
     * The document types an ID check is made on, each with its words. Proof of address is not one.
     *
     * @return array<string, string> The words, by value.
     */
    public static function documentTypes(): array
    {
        $words = [];
        foreach ([IdentityDocumentType::DrivingLicense, IdentityDocumentType::IdCard, IdentityDocumentType::Passport] as $type) {
            $words[$type->value] = match ($type) {
                IdentityDocumentType::DrivingLicense => 'Driving license',
                IdentityDocumentType::IdCard => 'ID card',
                IdentityDocumentType::Passport => 'Passport',
            };
        }

        return $words;
    }
}
