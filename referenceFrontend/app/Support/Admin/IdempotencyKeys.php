<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\RefusalCode;
use App\Contracts\RandomSource;
use App\Services\Admin\AdminFeedback;
use Illuminate\Http\Request;

/**
 * The idempotency key a form carries to an operation that takes one (docs/design.md API-4, R64): drawn
 * anew for each view of the page, but for the view after a sending whose outcome is not known
 * (`unavailable`, `unexpected`, `idempotencyKeyInFlight`). There the key that was sent is put back, so
 * that pressing again repeats that sending and is answered with its first result, and a second press
 * never makes a second record. The form sends it in the field {@see FIELD}.
 */
final readonly class IdempotencyKeys
{
    /** The form's field that carries the key. */
    public const string FIELD = 'idempotencyKey';

    /** The refusals after which a sending's outcome is not known, so its key is kept for a repeat. */
    private const array UNSURE = [RefusalCode::Unavailable, RefusalCode::Unexpected, RefusalCode::IdempotencyKeyInFlight];

    /** How many random bytes a key is made of. */
    private const int BYTES = 16;

    /**
     * @param  RandomSource  $random  Where a new key comes from.
     */
    public function __construct(private RandomSource $random) {}

    /**
     * The key one form of the page carries now.
     *
     * @param  Request  $request  The request for the page, with what the last sending of the form left.
     * @param  ?string  $form  The form's name on its page, as its refusal names it; null for a page's one form.
     */
    public function forForm(Request $request, ?string $form): string
    {
        $refused = $request->session()->get(AdminFeedback::REFUSAL);
        $sent = $request->old(self::FIELD);
        if (is_array($refused) && ($refused['form'] ?? null) === $form && is_string($sent) && preg_match('/^[0-9a-f]{32}$/', $sent) === 1
            && in_array(RefusalCode::tryFrom(is_string($refused['code'] ?? null) ? $refused['code'] : ''), self::UNSURE, true)) {
            return $sent;
        }

        return bin2hex($this->random->bytes(self::BYTES));
    }
}
