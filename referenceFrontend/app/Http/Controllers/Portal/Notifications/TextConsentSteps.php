<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Notifications;

use Illuminate\Contracts\Session\Session;

/**
 * Which step of agreeing to texts a browser is at (docs/design.md MSG-9, D230), kept in its session so
 * that every step is drawn at the one address of the form's page, and a modal opened there draws each
 * step in itself. Three steps: the number with Continue, before anything was asked; the code, once one
 * was texted to the number; and the wording, once the API answered that the number is confirmed. A step
 * holds for the number on the person's record when it was taken, so a number changed on the profile
 * since starts again at the first step. Only the number and the step are kept, never the code. Whether
 * the number is confirmed stays the API's to say: agreeing at a number it does not hold as confirmed is
 * refused there.
 */
final readonly class TextConsentSteps
{
    /** The first step: the number and Continue. */
    public const string START = 'start';

    /** The second step: the code texted to the number. */
    public const string CODE = 'code';

    /** The last step: the wording and the agreement. */
    public const string WORDING = 'wording';

    /** Where the step is kept in the browser's session. */
    private const string SESSION = 'portal.textConsent';

    /**
     * @param  Session  $session  The browser's session.
     */
    public function __construct(private Session $session) {}

    /**
     * The step for the number now on the person's record.
     *
     * @param  string  $phone  The number on the record, as written there.
     * @return self::START|self::CODE|self::WORDING
     */
    public function stepFor(string $phone): string
    {
        $kept = $this->session->get(self::SESSION);
        if (! is_array($kept) || ($kept['phone'] ?? null) !== $phone) {
            return self::START;
        }

        return match ($kept['step'] ?? null) {
            self::CODE => self::CODE,
            self::WORDING => self::WORDING,
            default => self::START,
        };
    }

    /**
     * The number the code was texted to, in the full form the API gave it; null when none was kept.
     *
     * @param  string  $phone  The number on the record, as written there.
     */
    public function textedTo(string $phone): ?string
    {
        $kept = $this->session->get(self::SESSION);
        if (! is_array($kept) || ($kept['phone'] ?? null) !== $phone || ! is_string($kept['textedTo'] ?? null)) {
            return null;
        }

        return $kept['textedTo'];
    }

    /**
     * A code was texted to the number: the next step asks for it.
     *
     * @param  string  $phone  The number on the record, as written there.
     * @param  string  $textedTo  The number in full form, as the API answered it.
     */
    public function codeSent(string $phone, string $textedTo): void
    {
        $this->session->put(self::SESSION, ['phone' => $phone, 'step' => self::CODE, 'textedTo' => $textedTo]);
    }

    /**
     * The API answered that the number is confirmed: the next step is the wording.
     *
     * @param  string  $phone  The number on the record, as written there.
     */
    public function confirmed(string $phone): void
    {
        $this->session->put(self::SESSION, ['phone' => $phone, 'step' => self::WORDING]);
    }

    /**
     * The person agreed: nothing more is kept.
     */
    public function forget(): void
    {
        $this->session->forget(self::SESSION);
    }
}
