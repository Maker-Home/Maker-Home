<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Contracts\PathRecordAnswer;
use App\Http\Controllers\Api\Purchases\ReadPurchase;
use App\Http\Resources\Purchases\Purchase as PurchaseAnswer;
use App\Models\Purchases\Purchase;
use App\Support\Api\Caller;
use App\Support\Api\ResolvedPath;
use Illuminate\Http\Request;

/**
 * A purchase as its read gives it, built again under the locks its writes take, for the check of a write's
 * `If-Match` (docs/design.md API-26, PAY-16): so a buyer pays, or completes, the purchase as they were shown it,
 * its lines, its discount and its donation.
 *
 * The read gives a purchase to a caller who holds its secret, whoever they are, so the secret the write sends
 * is held to it here as the read holds it, and a caller without it drew no version, is asked no tag, and is
 * refused by the write itself as one who names nothing. Its writes lock its row first
 * ({@see Purchases::locked()}), all but completing it, which takes its type's locks for placing what it buys
 * before the row: completing is answered under its own name ({@see PurchaseCompletionAnswer}), so the check
 * takes the locks in the order that write takes them.
 */
final readonly class PurchaseRecordAnswer implements PathRecordAnswer
{
    /** The path parameter that names a purchase. */
    public const string PARAMETER = 'purchaseId';

    /** The field of the body, or the query, that carries the purchase's secret. */
    private const string SECRET = 'secret';

    /**
     * @param  Request  $request  The write's request, which carries the secret.
     * @param  Purchases  $purchases  The secret's check, the row's lock and the read's view.
     */
    public function __construct(
        private Request $request,
        private Purchases $purchases,
    ) {}

    /**
     * Take the purchase's locks, and answer it as {@see ReadPurchase} would; nothing to a caller without its
     * secret.
     *
     * @param  ResolvedPath  $path  The path's records, the purchase among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndAnswer(ResolvedPath $path, Caller $caller): ?PurchaseAnswer
    {
        $named = self::provenIn($path, $this->request, $this->purchases);

        return $named === null ? null : PurchaseAnswer::of($this->purchases->view($this->purchases->locked($named)));
    }

    /**
     * The purchase a write's path names, where the request holds its secret as its read holds it; null
     * otherwise.
     *
     * @param  ResolvedPath  $path  The path's records, the purchase among them.
     * @param  Request  $request  The write's request, whose body or query carries the secret.
     * @param  Purchases  $purchases  The secret's check.
     */
    public static function provenIn(ResolvedPath $path, Request $request, Purchases $purchases): ?Purchase
    {
        $named = $path->records[self::PARAMETER] ?? null;
        $secret = $request->input(self::SECRET);

        return $named instanceof Purchase && is_string($secret) && $purchases->holdsSecret($named, $secret) ? $named : null;
    }
}
