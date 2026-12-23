<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\Services\Admin\FormOutcome;
use App\Support\Hardware\TabletSigning;
use Illuminate\Http\RedirectResponse;

/**
 * `DELETE /hardware/sign/{signatureRequestId}`: Cancel on a document at a check-in tablet, which forgets the
 * code the tablet keeps for the request and goes back to check-in (HW-11, AGR-6).
 *
 * The person stays arrived, waiting to sign, as the server holds them.
 */
final readonly class CancelTabletSigning
{
    /**
     * @param  TabletSigningPlace  $place  Where the page goes back to.
     * @param  FormOutcome  $outcome  Back to the screen the signing was started from.
     */
    public function __construct(
        private TabletSigning $signing,
        private TabletSigningPlace $place,
        private FormOutcome $outcome,
    ) {}

    /**
     * The press.
     */
    public function __invoke(string $signatureRequestId): RedirectResponse
    {
        $back = $this->place->back($signatureRequestId);
        $this->signing->forget($signatureRequestId);

        return $this->outcome->showKept($back);
    }
}
