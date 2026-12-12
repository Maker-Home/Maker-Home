<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use Illuminate\Http\Request;

/**
 * The tick box above the full name on a page that signs an agreement for an adult (docs/design.md D282):
 * "I have read this and I agree." The page requires it, and so does the form's handling, for a browser
 * with script off or one that does not check a required box. No operation takes it and nothing of it is
 * kept: the call that signs is the signing, and it is not made until the box is ticked.
 */
final class AgreementTick
{
    /** The tick box's name in the form. */
    public const string FIELD = 'agreed';

    /** The tick box's value when it is ticked. */
    public const string TICKED = '1';

    /** What the tick box says. */
    public const string LABEL = 'I have read this and I agree.';

    /** What the page says where the form came without the box ticked. */
    public const string NOT_TICKED = 'Tick the box to say you agree, then press Sign.';

    /**
     * Whether the form came with the box ticked.
     *
     * @param  Request  $request  The form.
     */
    public static function isTicked(Request $request): bool
    {
        return $request->input(self::FIELD) === self::TICKED;
    }

    /**
     * The refusal the page shows where the box was not ticked, read as the API's refusal of a field is
     * read, so the box is marked.
     */
    public static function refusal(): Refusal
    {
        return new Refusal(new RefusalError(
            RefusalCode::InvalidArgument->value,
            self::NOT_TICKED,
            'The frontend did not sign: the box that says the person agrees was not ticked.',
            [self::FIELD => 'Tick this box to sign.'],
            null,
            null,
            null, null, null, null,
            null,
            null,
            null,
            null,
            null,
            null,
        ));
    }
}
