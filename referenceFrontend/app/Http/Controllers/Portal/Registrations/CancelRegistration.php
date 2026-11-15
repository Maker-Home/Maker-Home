<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/registrations/{eventRegistrationId}/cancellation`: cancel one of the person's
 * registrations from their page of registrations (docs/design.md EVT-7, POR-8), and go back to it
 * ({@see Cancellations}).
 */
final readonly class CancelRegistration
{
    /** The form's name on the page of registrations, as its refusal names it. */
    public const string FORM = 'cancelRegistration';

    /**
     * @param  Cancellations  $cancellations  Cancels.
     * @param  UrlGenerator  $urls  The page of registrations.
     */
    public function __construct(
        private Cancellations $cancellations,
        private UrlGenerator $urls,
    ) {}

    /**
     * Cancel.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $eventRegistrationId  The registration's id, from the path.
     */
    public function __invoke(Request $request, string $eventRegistrationId): RedirectResponse
    {
        return $this->cancellations->cancel($request, $eventRegistrationId, self::FORM, $this->urls->route('portal.registrations'));
    }
}
