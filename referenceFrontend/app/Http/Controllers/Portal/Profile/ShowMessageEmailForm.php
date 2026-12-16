<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\Person;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\RecordTags;
use App\Support\Portal\EmailLines;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/profile/message-email`: the form that sends one's own messages to an address other than the
 * one they sign in with (docs/design.md POR-9, MEM-21, `readPerson`), a form's own page, which the profile
 * opens in a modal over itself and which is a page of its own with script off. It says which address they
 * still sign in with, and starts from the separate address they set, or empty where there is none. After a
 * refusal it starts from what was typed. It is saved by {@see SetMessageEmail}.
 */
final readonly class ShowMessageEmailForm
{
    /** The page's title, and the profile's link to it. */
    public const string TITLE = 'Send messages to a different address';

    /**
     * @param  PortalPerson  $person  Whose address it is.
     * @param  PortalResponses  $responses  The page when the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  UrlGenerator  $urls  The profile and where the form is sent.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private PortalPerson $person,
        private PortalResponses $responses,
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
            return $this->responses->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', self::TITLE);
        }

        return new Response($this->views->make('portal.profile.messageEmail', [
            'signIn' => $record->signInAddress,
            'value' => EmailLines::forMessages($record) ?? '',
            'form' => SetMessageEmail::FORM,
            'etag' => RecordTags::forForm($request, SetMessageEmail::FORM, $record->etag),
            'action' => $this->urls->route('portal.profile.messageEmail.set'),
            'back' => $this->urls->route('portal.profile'),
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}
