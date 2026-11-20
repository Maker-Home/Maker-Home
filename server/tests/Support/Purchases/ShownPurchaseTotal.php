<?php

declare(strict_types=1);

namespace Tests\Support\Purchases;

use App\Services\Purchases\Purchases;
use Illuminate\Contracts\Foundation\Application;

/**
 * What a start of a purchase's checkout sends as `expectedTotal`, as a client gets it: the purchase's
 * `price.total` as its read gives it now.
 */
final class ShownPurchaseTotal
{
    /**
     * The total the purchase's read gives now; an amount of 0 for an id that names no purchase.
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
        $total = 0;
        foreach ($purchases->view($purchase)->lines as $line) {
            $total += $line->total()->amount;
        }

        return ['amount' => $total, 'currency' => $purchase->currency];
    }
}
