<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\SecondFactors;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/security/secondFactors`: a person's own second factors as `readSecondFactors` answers
 * them (docs/design.md SEC-2, D199): their authenticator apps, each with a button that removes it, how
 * many passkeys and security keys they have with the way to their own page, how many recovery codes are
 * left unused, and whether a set-up is due because they hold a role and have none. From here they add an
 * app or make a new set of recovery codes; while a sign-in keeps a page to go on to once the set-up is
 * done, Continue is offered, which goes on to it ({@see FinishSecondFactors}). No secret and no code is ever on this page: a new
 * app's secret is on the page that answers the press that begins it, and recovery codes on the page that
 * answers the press that makes them.
 */
final readonly class ShowSecondFactors
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose factors these are.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->answers->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', 'Second factors');
        }
        $factors = $this->api->readSecondFactors($token->personId);
        if ($factors instanceof Refusal) {
            return $this->answers->refusedPage($factors, 'readSecondFactors', 'Second factors');
        }

        return new Response($this->views->make('portal.secondFactors.show', [
            'factors' => $factors,
            'continues' => $this->session->has(FinishSecondFactors::AFTER_SET_UP),
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}
