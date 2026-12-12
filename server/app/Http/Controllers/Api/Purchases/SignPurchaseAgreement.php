<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Purchases;

use App\Http\Requests\Purchases\SignPurchaseAgreementRequest;
use App\Http\Resources\Purchases\Purchase as PurchaseResource;
use App\Models\Purchases\Purchase;
use App\Services\Purchases\PurchaseCallers;
use App\Services\Purchases\Purchases;
use App\Support\Refusal;

/**
 * Sign an agreement a purchase asks (docs/design.md AGR-2, D243): the page that shows the agreement's whole
 * text, on a page of its own, calls it once the person has read it and typed their name. The signature is
 * kept with the purchase, with the moment it was signed, and becomes the person's own when completing the
 * purchase puts them on record. It is for a person the purchase will put on record: a buyer on record signs
 * on their own record with signAgreement, and the purchase reads it there.
 *
 * Anyone may call it with the purchase's secret. It keeps an idempotency key.
 */
final readonly class SignPurchaseAgreement
{
    /**
     * @param  Purchases  $purchases  Keeps the signature.
     * @param  PurchaseCallers  $callers  The reauthentication of its secret.
     */
    public function __construct(
        private Purchases $purchases,
        private PurchaseCallers $callers,
    ) {}

    /**
     * Sign it.
     *
     * @param  SignPurchaseAgreementRequest  $request  The secret, the agreement and version, the name and for whom.
     * @param  Purchase  $purchaseId  The purchase the path named.
     * @return PurchaseResource|Refusal A refusal with code `notFound` for a wrong secret; `purchaseExpired` for
     *                                  a purchase no longer open; `versionNotCurrent` for a version that is
     *                                  not the current one; `invalidArgument` for an agreement the purchase does not
     *                                  ask for that person, or one a buyer on record signs on their own record.
     */
    public function __invoke(SignPurchaseAgreementRequest $request, Purchase $purchaseId): PurchaseResource|Refusal
    {
        $proven = $this->callers->proven($request, $purchaseId, $request->secret());
        if ($proven instanceof Refusal) {
            return $proven;
        }
        $signed = $this->purchases->sign($purchaseId, $request->documentId(), $request->versionNumber(), $request->nameAsSigned(), $request->attendee());

        return $signed instanceof Refusal ? $signed : PurchaseResource::of($signed);
    }
}
