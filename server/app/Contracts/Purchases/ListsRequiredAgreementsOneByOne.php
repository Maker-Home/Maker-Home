<?php

declare(strict_types=1);

namespace App\Contracts\Purchases;

use App\Support\Purchases\AskedAgreement;
use App\Support\Purchases\PurchaseContext;

/**
 * The page-wide form of {@see PurchaseType::listRequiredAgreements()} for a type whose answer for one purchase
 * reads nothing the others of a page share: it asks the single form of each.
 */
trait ListsRequiredAgreementsOneByOne
{
    /**
     * Each agreement each of some purchases asks, as {@see PurchaseType::listRequiredAgreements()} answers it for each.
     *
     * @param  list<PurchaseContext>  $purchases  The purchases, each of this type.
     * @return array<int, list<AskedAgreement>> By the purchase's row key, for each given.
     */
    #[\Override]
    public function listRequiredAgreementsOfEach(array $purchases): array
    {
        $asked = [];
        foreach ($purchases as $purchase) {
            $asked[$purchase->purchase->id] = $this->listRequiredAgreements($purchase);
        }

        return $asked;
    }
}
