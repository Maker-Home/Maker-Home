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
 * (`unavailable`, `unexpected`, `idempotencyKeyInFlight`), or that was refused because the key was used
 * already with other details (`idempotencyKeyReused`), which proves the first sending reached the
 * server. There the key that was sent is put back, so that pressing again repeats that sending and is
 * answered as the first was, and a second press never makes a second record. The form sends it in the
 * field {@see FIELD}. These refusals are named here alone ({@see keepsKey()}), and every page that keeps
 * a key, or a record's tag with it, reads them from here.
 */
final readonly class IdempotencyKeys
{
    /** The form's field that carries the key. */
    public const string FIELD = 'idempotencyKey';

    /** The refusals after which a form keeps the key it sent: an outcome not known, or the key used already. */
    private const array KEPT = [RefusalCode::Unavailable, RefusalCode::Unexpected, RefusalCode::IdempotencyKeyInFlight, RefusalCode::IdempotencyKeyReused];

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
            && self::keepsKey(RefusalCode::tryFrom(is_string($refused['code'] ?? null) ? $refused['code'] : ''))) {
            return $sent;
        }

        return $this->fresh();
    }

    /**
     * The key one form of the page carries now, as {@see forForm()} gives it, and also the key it sent where
     * the form was drawn again with what was typed and nothing sent ({@see AdminFeedback::sentBack()}), as a
     * Cancel of the dialog that confirms it is the person draws it, so a press after it repeats that sending.
     *
     * @param  Request  $request  The request for the page, with what the last sending of the form left.
     * @param  string  $form  The form's name on its page, as its refusal names it.
     */
    public function forFormSentBack(Request $request, string $form): string
    {
        $sent = $request->old(self::FIELD);
        if ($request->session()->get(AdminFeedback::SENT_BACK) === $form && is_string($sent) && preg_match('/^[0-9a-f]{32}$/', $sent) === 1) {
            return $sent;
        }

        return $this->forForm($request, $form);
    }

    /**
     * A new key, for a form that sends something new.
     */
    public function fresh(): string
    {
        return bin2hex($this->random->bytes(self::BYTES));
    }

    /**
     * Whether a form refused with a code goes on carrying the key it sent: after a sending whose outcome
     * is not known, and after one refused because its key was used already with other details.
     *
     * @param  ?RefusalCode  $code  The refusal's code; null for a code this client does not know.
     */
    public static function keepsKey(?RefusalCode $code): bool
    {
        return in_array($code, self::KEPT, true);
    }
}
