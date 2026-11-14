<?php

declare(strict_types=1);

namespace Providers\PayPal;

use App\Contracts\Capabilities\ProviderFailure;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * One answer of PayPal's REST API, as its documentation gives it: a status and a JSON body, empty for an
 * answer with no content. A refused call names its error in `name` and, for a call that was understood
 * and turned down, the issue in `details[0].issue` (such as `INSTRUMENT_DECLINED`); both are PayPal's own
 * codes and carry nothing of the payer. A body that is not JSON is kept as none, and the answer is then
 * never taken as having done what was asked.
 *
 * A status in the 400s is PayPal turning the call away: it did nothing. Any other answer that is not a
 * success, PayPal failing on its side above all, may come after it acted, so a call that moves money or
 * changes a saved account is never answered as not done on it ({@see notDone()}).
 */
final readonly class PayPalAnswer
{
    /**
     * @param  int  $status  The HTTP status.
     * @param  array<array-key, mixed>  $body  The decoded body; empty for none.
     */
    public function __construct(
        public int $status,
        public array $body,
        public bool $understood = true,
    ) {}

    /**
     * Whether the call did it: a status in the 200s, with a body that reads.
     */
    public function succeeded(): bool
    {
        return $this->understood && $this->status >= 200 && $this->status < 300;
    }

    /**
     * The issue PayPal names for a call it turned down, or its error's name where it names no issue; null
     * when it names neither in a code's form.
     */
    public function issue(): ?string
    {
        $details = $this->body['details'] ?? null;
        $issue = is_array($details) && is_array($details[0] ?? null) ? ($details[0]['issue'] ?? null) : null;
        $issue ??= $this->body['name'] ?? null;

        return is_string($issue) && preg_match('/^[A-Z0-9_]{1,100}$/', $issue) === 1 ? $issue : null;
    }

    /**
     * Whether PayPal says the thing asked about does not exist.
     */
    public function notFound(): bool
    {
        return $this->status === 404;
    }

    /**
     * The refusal of a read whose answer cannot be taken as what was asked: over the limit, PayPal failing
     * on its side, refusing the app, or a status the call does not expect. A read changes nothing, so it
     * did nothing whatever came back. Nothing of the body is carried.
     *
     * @param  string  $what  What was asked, for an admin.
     */
    public function unavailable(string $what): Refusal
    {
        $why = match (true) {
            $this->status === 429 => "PayPal is over its rate limit for {$what}.",
            $this->status === 401 || $this->status === 403 => "PayPal refused the app's credentials for {$what} (".($this->issue() ?? 'no issue named').').',
            $this->status >= 500 => "PayPal failed on its side at {$what} (status {$this->status}).",
            default => "PayPal answered {$what} with status {$this->status} (".($this->issue() ?? 'no issue named').').',
        };

        return new Refusal(RefusalCode::Unavailable, $why, 'The payment company did not answer as its documentation gives.');
    }

    /**
     * The refusal of a call that acts, for an answer that is not its success, when PayPal turned the call
     * away and so did nothing: a status in the 400s. Any other answer may have come after PayPal acted, so
     * it is never a refusal: the call throws, and the core holds its outcome as unknown and reads it again.
     *
     * @param  string  $what  What was asked, for an admin.
     *
     * @throws ProviderFailure When PayPal may have acted: it failed on its side, or answered a status, or
     *                         a body, the call does not expect.
     */
    public function notDone(string $what): Refusal
    {
        if ($this->status >= 400 && $this->status < 500) {
            return $this->unavailable($what);
        }

        throw new ProviderFailure("PayPal answered {$what} with status {$this->status}, which does not say whether it acted.");
    }
}
