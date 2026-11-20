<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\Person;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\RecordTags;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/profile/photo/edit`: the form that adds or replaces the person's photo (docs/design.md
 * MEM-13, DIR-1), a form's own page, which the profile opens in a modal over itself: one field that
 * chooses a picture, and one button. The person's own record is read for its version tag, which the
 * form carries ({@see RecordTags}), since the photo is part of the record; the profile shows the photo
 * there is.
 */
final readonly class ShowPhotoForm
{
    /** The page's title. */
    public const string TITLE = 'Your photo';

    /**
     * @param  PortalPerson  $person  Whose photo it is.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  UrlGenerator  $urls  The profile and where the form is sent.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private PortalPerson $person,
        private PortalAnswers $answers,
        private Session $session,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    public function __invoke(Request $request): Response
    {
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->answers->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', self::TITLE);
        }

        return new Response($this->views->make('portal.profile.photo', [
            'etag' => RecordTags::forForm($request, SetPhoto::FORM, $record->etag),
            'action' => $this->urls->route('portal.profile.photo.set'),
            'back' => $this->urls->route('portal.profile'),
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}
