<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\NoShows;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\NoShowAppealSubjects;
use App\Services\Portal\PortalResponses;
use App\Support\Addresses\Addresses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/no-shows/{registrationId}/appeal`: Appeal, a form's own page that the home's To finish
 * and the person's registrations open in the modal (docs/design.md EVT-22). It says the class and the day
 * it ended ({@see NoShowAppealSubjects}) and asks the reason. A guardian opens it for their child's no-show
 * as for their own, since the server decides who may appeal. The form carries its own idempotency key
 * ({@see IdempotencyKeys}), the one sent again after a sending whose outcome is not known. A refusal comes
 * back here in the server's words, with the reason typed.
 */
final readonly class ShowNoShowAppeal
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiClient  $api  The API.
     * @param  NoShowAppealSubjects  $subjects  The registration and its class's day.
     * @param  PortalResponses  $responses  The page when the registration cannot be read.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Session  $sessionStore  What the last sending of the form left.
     * @param  UrlGenerator  $urls  The page it comes back to and the form's address.
     * @param  Addresses  $addresses  The pages of a program and of a session.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiClient $api,
        private NoShowAppealSubjects $subjects,
        private PortalResponses $responses,
        private IdempotencyKeys $keys,
        private Session $sessionStore,
        private UrlGenerator $urls,
        private Addresses $addresses,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page it comes back to and what the last sending left.
     * @param  string  $registrationId  The no-show's registration, from the path.
     */
    public function __invoke(Request $request, string $registrationId): Response
    {
        $this->access->token();
        $subject = $this->subjects->read($this->api, $this->api, $registrationId);
        if ($subject instanceof Refusal) {
            return $this->responses->refusedPage($subject, 'readRegistration', NoShowAppealForm::TITLE);
        }
        $carried = NoShowAppealForm::carried($request);

        return new Response($this->views->make('portal.noShows.appeal', [
            'title' => NoShowAppealForm::TITLE,
            'classTitle' => $subject['registration']->session->name,
            'day' => $subject['day'],
            'carried' => $carried,
            'back' => NoShowAppealForm::backTo($request, $this->urls, $this->addresses),
            'action' => $this->urls->route('portal.noShowAppeal.send', ['registrationId' => $registrationId]),
            'idempotencyKey' => $this->keys->forForm($request, NoShowAppealForm::FORM),
            'faults' => FormFaults::fromSession($this->sessionStore),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
