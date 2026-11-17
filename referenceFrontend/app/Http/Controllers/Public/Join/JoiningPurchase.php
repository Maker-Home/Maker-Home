<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\ApiClient;
use App\ApiClient\Purchase;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Api\RefusalsForPeople;
use App\Services\Purchases\KeptPurchase;
use App\Services\Purchases\PurchaseSessions;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * What every page of a purchase being joined shares: the purchase as this browser's session keeps it,
 * read with its secret, and the page that says it cannot be found here. A purchase another browser
 * started, or one the server no longer has, is that page: it says joining is finished in the browser it
 * was started in, and offers to start again. Any other refusal of the read is answered for the page to
 * draw in the server's words.
 */
final readonly class JoiningPurchase
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PurchaseSessions  $purchases  The purchases this session started.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PurchaseSessions $purchases,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * Whether the purchase's page shows back the email address its confirmation goes to, with the way to
     * change it: for a visitor who typed one.
     *
     * @param  KeptPurchase  $kept  The purchase.
     */
    public static function showsAddress(KeptPurchase $kept): bool
    {
        return ! $kept->onRecord && $kept->email !== null;
    }

    /**
     * The purchase this session keeps under that id.
     *
     * @param  string  $purchaseId  The purchase's id, from the path.
     * @return ?KeptPurchase Null where this session did not start it.
     */
    public function kept(string $purchaseId): ?KeptPurchase
    {
        return $this->purchases->find($purchaseId);
    }

    /**
     * Read the purchase with its secret.
     *
     * @param  KeptPurchase  $kept  The purchase, with its secret.
     * @return Purchase|ShownRefusal|null The purchase; a refusal of the read in the server's words; null
     *                                    where the server has no such purchase any more.
     */
    public function read(KeptPurchase $kept): Purchase|ShownRefusal|null
    {
        $read = $this->api->readPurchase($kept->id, $kept->secret);
        if (! $read instanceof Refusal) {
            return $read;
        }
        $shown = $this->refusals->forPerson($read, 'readPurchase');

        return $shown->knownCode() === RefusalCode::NotFound ? null : $shown;
    }

    /**
     * The page that says the purchase is not found in this browser, with the way to start again.
     */
    public function notHere(): Response
    {
        return new Response($this->views->make('public.join.notHere')->render(), 404, ['Cache-Control' => 'no-store, private']);
    }
}
