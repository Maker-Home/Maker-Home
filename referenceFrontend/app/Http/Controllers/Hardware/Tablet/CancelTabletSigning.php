<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\Services\Admin\FormOutcome;
use App\Support\Hardware\TabletSigning;
use Illuminate\Http\RedirectResponse;

/**
 * `DELETE /hardware/sign/{signatureRequestId}`: Cancel, on a document at a check-in tablet
 * (docs/design.md HW-11, AGR-6): forgets the code the tablet keeps for the request and goes back to
 * check-in. The person stays arrived, waiting to sign, as the server holds them.
 */
final readonly class CancelTabletSigning
{
    /**
     * @param  TabletSigning  $signing  The code the tablet keeps.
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
     *
     * @param  string  $signatureRequestId  The request, from the path.
     */
    public function __invoke(string $signatureRequestId): RedirectResponse
    {
        $back = $this->place->back($signatureRequestId);
        $this->signing->forget($signatureRequestId);

        return $this->outcome->showKept($back);
    }
}
