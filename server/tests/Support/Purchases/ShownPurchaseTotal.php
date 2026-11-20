<?php

declare(strict_types=1);

namespace Tests\Support\Purchases;

use App\Services\Purchases\Purchases;
use Illuminate\Contracts\Foundation\Application;

/**
 * What a start of a purchase's checkout sends as `expectedTotal`, as a client gets it: the purchase's
 * `amountDue` as its read gives it now, its total less the buyer's credit that comes off.
 */
final class ShownPurchaseTotal
{
    /**
     * What is due as the purchase's read gives it now; an amount of 0 for an id that names no purchase.
     *
     * @param  Application  $app  The application.
     * @param  string|mixed  $purchaseId  The purchase's public id, as an answer of the API gave it.
     * @return array{amount: int, currency: string}
     */
    public static function of(Application $app, mixed $purchaseId): array
    {
        $purchases = $app->make(Purchases::class);
        $purchase = is_string($purchaseId) ? $purchases->find($purchaseId) : null;
        if ($purchase === null) {
            return ['amount' => 0, 'currency' => 'USD'];
        }
        $view = $purchases->view($purchase);
        $total = 0;
        foreach ($view->lines as $line) {
            $total += $line->total()->amount;
        }

        return ['amount' => $total - $view->creditApplied, 'currency' => $purchase->currency];
    }
}
