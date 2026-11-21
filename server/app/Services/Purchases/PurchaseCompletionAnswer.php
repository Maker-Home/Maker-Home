<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Contracts\PathRecordAnswer;
use App\Http\Controllers\Api\Purchases\ReadPurchase;
use App\Http\Resources\Purchases\Purchase as PurchaseAnswer;
use App\Support\Api\Caller;
use App\Support\Api\ResolvedPath;
use Illuminate\Http\Request;

/**
 * A purchase as its read gives it, built again under the locks completing it takes, in their order
 * ({@see PurchasePlacing::lockToComplete()}): its type's locks for placing what it buys, then its row. Answered
 * under the name `purchaseCompletion` for the check of that write's `If-Match` (docs/design.md API-26, PAY-16),
 * so the buyer completes the purchase as they were shown it. As {@see PurchaseRecordAnswer} answers it, to a
 * caller who holds its secret, and to nobody else.
 */
final readonly class PurchaseCompletionAnswer implements PathRecordAnswer
{
    /** The name the purchase is answered under for completing it. */
    public const string NAME = 'purchaseCompletion';

    /**
     * @param  Request  $request  The write's request, which carries the secret.
     * @param  Purchases  $purchases  The secret's check and the read's view.
     * @param  PurchasePlacing  $placing  The locks completing takes.
     */
    public function __construct(
        private Request $request,
        private Purchases $purchases,
        private PurchasePlacing $placing,
    ) {}

    /**
     * Take the locks completing takes, and answer the purchase as {@see ReadPurchase} would; nothing to a
     * caller without its secret.
     *
     * @param  ResolvedPath  $path  The path's records, the purchase among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndAnswer(ResolvedPath $path, Caller $caller): ?PurchaseAnswer
    {
        $named = PurchaseRecordAnswer::provenIn($path, $this->request, $this->purchases);

        return $named === null ? null : PurchaseAnswer::of($this->purchases->view($this->placing->lockToComplete($named)));
    }
}
