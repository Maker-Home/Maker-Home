<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Purchases\CompletePurchase;
use App\Http\Controllers\Api\Purchases\ReadPurchase;
use App\Http\Resources\Purchases\Purchase as PurchaseResource;
use App\Models\Purchases\Purchase;
use App\Support\Api\Caller;
use App\Support\Api\ResolvedPath;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * A purchase as its read gives it, built again under the locks its writes take, for the check of a write's
 * `If-Match` (docs/design.md API-26, PAY-16): so a buyer pays, or completes, the purchase as they were shown it,
 * its lines, its discount and its donation.
 *
 * The read gives a purchase to a caller who holds its secret, whoever they are, so the secret the write sends
 * is held to it here as the read holds it, and a caller without it drew no version, is asked no tag, and is
 * refused by the write itself as one who names nothing. Its writes lock its row first
 * ({@see Purchases::locked()}), all but completing it ({@see CompletePurchase}), which takes its type's locks
 * for placing what it buys before the row ({@see PurchasePlacing::lockToComplete()}): where the request's
 * route is that write, the check takes those, in the order that write takes them.
 */
final readonly class PurchaseRecordResource implements PathRecordResource
{
    /** The path parameter that names a purchase. */
    public const string PARAMETER = 'purchaseId';

    /** The field of the body, or the query, that carries the purchase's secret. */
    private const string SECRET = 'secret';

    /**
     * @param  Request  $request  The write's request, which carries the secret, and whose route says whether it
     *                            completes the purchase.
     * @param  Purchases  $purchases  The secret's check, the row's lock and the read's view.
     * @param  PurchasePlacing  $placing  The locks completing takes.
     */
    public function __construct(
        private Request $request,
        private Purchases $purchases,
        private PurchasePlacing $placing,
    ) {}

    /**
     * Take the purchase's locks, and answer it as {@see ReadPurchase} would; nothing to a caller without its
     * secret.
     *
     * @param  ResolvedPath  $path  The path's records, the purchase among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?PurchaseResource
    {
        $named = self::provenIn($path, $this->request, $this->purchases);
        if ($named === null) {
            return null;
        }
        $route = $this->request->route();
        $completes = $route instanceof Route && $route->getControllerClass() === CompletePurchase::class;

        return PurchaseResource::of($this->purchases->view($completes ? $this->placing->lockToComplete($named) : $this->purchases->locked($named)));
    }

    /**
     * The purchase a write's path names, where the request holds its secret as its read holds it; null
     * otherwise.
     *
     * @param  ResolvedPath  $path  The path's records, the purchase among them.
     * @param  Request  $request  The write's request, whose body or query carries the secret.
     * @param  Purchases  $purchases  The secret's check.
     */
    private static function provenIn(ResolvedPath $path, Request $request, Purchases $purchases): ?Purchase
    {
        $named = $path->records[self::PARAMETER] ?? null;
        $secret = $request->input(self::SECRET);

        return $named instanceof Purchase && is_string($secret) && $purchases->holdsSecret($named, $secret) ? $named : null;
    }
}
