<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\Support\Admin\FormFaults;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/registrations/{registrationId}/cancellation`: cancel one of the person's
 * registrations from their page of registrations (docs/design.md EVT-7, POR-8), and go back to it
 * ({@see Cancellations}). Each registration's box is a form of its own ({@see self::form()}), so its refusal,
 * and the idempotency key kept after an unsure one, are its own.
 */
final readonly class CancelRegistration
{
    /** The form's name on the page of registrations, as its refusal names it. */
    public const string FORM = 'cancelRegistration';

    /**
     * The name of one registration's cancel box, as its refusal names it.
     *
     * @param  string  $registrationId  The registration's id.
     */
    public static function form(string $registrationId): string
    {
        return self::FORM.'-'.$registrationId;
    }

    /**
     * The refusal of any registration's cancel, which the page draws at the top of what is coming up.
     *
     * @param  FormFaults  $faults  What the last form left.
     */
    public static function refusalOf(FormFaults $faults): ?ShownRefusal
    {
        return $faults->form !== null && str_starts_with($faults->form, self::FORM.'-') ? $faults->refusal : null;
    }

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
     * @param  string  $registrationId  The registration's id, from the path.
     */
    public function __invoke(Request $request, string $registrationId): RedirectResponse
    {
        return $this->cancellations->cancel($request, $registrationId, self::form($registrationId), $this->urls->route('portal.registrations'));
    }
}
