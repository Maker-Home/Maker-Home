<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\ApiClient;
use App\ApiClient\Purchase;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\RefusalsForPeople;
use App\Services\Purchases\KeptPurchase;
use App\Services\Purchases\PurchaseSessions;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * What every page of a purchase being joined shares: the purchase as this browser's session keeps it,
 * read with its secret, and the page that says it cannot be found here. A purchase another browser
 * started, or one the server no longer has, is that page: it says joining is finished in the browser it
 * was started in, and offers to start again. Any other refusal of the read is answered for the page to
 * draw in the server's words. A press that pays or finishes a visitor's joining is refused here, before
 * any call, until the visitor ticks that the address shown is right.
 */
final readonly class JoiningPurchase
{
    /** The field of the tick that says the email address shown is right. */
    public const string ADDRESS_RIGHT = 'addressRight';

    /** What a press without that tick is told. */
    public const string CHECK_ADDRESS = 'Check the email address first.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PurchaseSessions  $purchases  The purchases this session started.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  AdminFeedback  $feedback  The refusal of a press without the tick, for the page.
     * @param  UrlGenerator  $urls  The purchase's page.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PurchaseSessions $purchases,
        private RefusalsForPeople $refusals,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * Whether the purchase's page shows back the email address its confirmation goes to, and a press asks
     * the tick that it is right: for a visitor who typed one.
     *
     * @param  KeptPurchase  $kept  The purchase.
     */
    public static function showsAddress(KeptPurchase $kept): bool
    {
        return ! $kept->onRecord && $kept->email !== null;
    }

    /**
     * Back to the purchase's page with the refusal, where a visitor pressed without ticking that the address
     * shown is right; null where the press may go on.
     *
     * @param  Request  $request  The press.
     * @param  KeptPurchase  $kept  The purchase.
     */
    public function addressUnchecked(Request $request, KeptPurchase $kept): ?RedirectResponse
    {
        if (! self::showsAddress($kept) || $request->input(self::ADDRESS_RIGHT) === '1') {
            return null;
        }
        $this->feedback->refused(new ShownRefusal(RefusalCode::Malformed->value, self::CHECK_ADDRESS, [self::ADDRESS_RIGHT => self::CHECK_ADDRESS]), ShowJoining::FORM);

        return new RedirectResponse(JoinSteps::purchasePage($this->urls, $kept->id), 303);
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
