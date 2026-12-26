<?php

declare(strict_types=1);

namespace App\Http\Resources\Payments;

use App\Support\Contract\Example;
use App\Support\Payments\HandOverOrdered;

/**
 * What recording saved methods handed over between payment companies did, as the API gives it
 * (PAY-48): how many wait for the receiving payment company to confirm each new token, and which
 * pairs named no saved method. It names no person and carries no token.
 */
#[Example(['ordered' => 42, 'unmatched' => [3]])]
final readonly class PaymentsHandOver
{
    /**
     * @param  int  $ordered  The pairs recorded, each waiting until the receiving plugin says its payment company holds the new token, when it becomes the saved method in place of the old.
     * @param  list<int>  $unmatched  The places, from 0, of the pairs whose old token names no saved method at another payment company, or whose new token cannot be a token; nothing was recorded for them.
     */
    public function __construct(
        public int $ordered,
        public array $unmatched,
    ) {}

    /**
     * The answer for what was recorded.
     *
     * @param  HandOverOrdered  $ordered  What was recorded.
     */
    public static function of(HandOverOrdered $ordered): self
    {
        return new self($ordered->ordered, $ordered->unmatched);
    }
}
