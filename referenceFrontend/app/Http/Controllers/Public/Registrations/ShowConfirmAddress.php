<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Registrations;

use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\OrganizationTime;
use App\Services\Links\LinkTokens;
use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /registrations/{eventRegistrationId}/addressConfirmation`: the page the button in a registration's
 * confirmation opens (docs/design.md EVT-4, SEC-32, D214). It names nobody and reads nothing: the link's
 * token reaches only the press. It says what the press does, and one button confirms the address. Once
 * pressed, it says the address is confirmed and what that gave: a way to sign in with a link sent to the
 * address, and, where an account already signs in with it, that the registration is now on that account.
 * Where this browser holds no token for the registration, it says to open the button in the email again.
 */
final readonly class ShowConfirmAddress
{
    /** The page's title. */
    public const string TITLE = 'Confirm your email address';

    /** The name of the page's form, for a refusal shown above it. */
    public const string FORM = 'confirmRegistrationAddress';

    /**
     * @param  LinkTokens  $tokens  The link's token.
     * @param  OrganizationTime  $organization  The organization's name, for the public layout.
     * @param  ClockInterface  $clock  Now.
     * @param  Session  $session  What the press left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private LinkTokens $tokens,
        private OrganizationTime $organization,
        private ClockInterface $clock,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $eventRegistrationId  The registration the link is for.
     */
    public function __invoke(string $eventRegistrationId): Response
    {
        $faults = FormFaults::fromSession($this->session);

        return new Response($this->views->make('public.registrations.confirmAddress', [
            'eventRegistrationId' => $eventRegistrationId,
            'held' => $this->tokens->tokenFor($eventRegistrationId, SinglePurposeLinkType::ConfirmRegistrationAddress->value, $this->clock->now()->getTimestamp()) !== null,
            'confirmed' => $faults->done === ConfirmAddress::DONE,
            'faults' => $faults,
            'organizationName' => $this->organization->name(),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
