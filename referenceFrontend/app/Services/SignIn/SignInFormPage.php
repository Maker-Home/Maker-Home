<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Services\Admin\AdminFeedback;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The frontend's sign-in page (docs/design.md API-13, SEC-70, D199), drawn in one place for its first
 * showing and for a refusal of either of its forms: Sign in with a passkey, then the address and the
 * password.
 *
 * Each time it is drawn the server is asked for a passkey challenge ({@see SignInFlow::beginPasskey()}),
 * good for one answer, which the page hands to the frontend's passkey script. On a page reached by an IP
 * address, where a browser refuses passkeys, nothing is asked and no passkey is offered, and neither is
 * one where the server gave no challenge. Every page here is marked not to be stored, since it carries a
 * passkey's challenge.
 *
 * Straight after a sign-out the server could not be told of (docs/design.md SEC-21), which the sign-out
 * keeps for this one request ({@see SIGN_OUT_NOT_FINISHED}), the page says above the form what that
 * leaves: this browser is signed out here and not signed back in by itself, and the sign-in at the server
 * lasts until it ends or is ended from another browser.
 */
final readonly class SignInFormPage
{
    /** What a sign-out the server could not be told of keeps for this page. */
    public const string SIGN_OUT_NOT_FINISHED = 'signOutNotFinished';

    /**
     * @param  SignInFlow  $signIn  The passkey's challenge.
     * @param  AdminFeedback  $feedback  Whether a sign-out just now could not tell the server.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private SignInFlow $signIn,
        private AdminFeedback $feedback,
        private Factory $views,
    ) {}

    /**
     * Draw the page.
     *
     * @param  Request  $request  The request, for the address the browser used.
     * @param  string  $address  The address put back in the address field; empty for none.
     * @param  ?ShownRefusal  $refusal  The server's refusal of a password, drawn above the password's fields; null for none.
     * @param  ?ShownRefusal  $passkeyRefusal  The server's refusal of a passkey, drawn above the passkey's button; null for none.
     * @param  int  $status  The answer's status.
     *
     * @throws \JsonException When the passkey options cannot be written as JSON.
     */
    public function draw(Request $request, string $address = '', ?ShownRefusal $refusal = null, ?ShownRefusal $passkeyRefusal = null, int $status = 200): Response
    {
        $options = SecondFactorStepPage::isNumberAddress($request->getHost()) ? null : $this->signIn->beginPasskey();
        $response = new Response($this->views->make('signIn.form', [
            'address' => $address,
            'refusal' => $refusal,
            'passkeyRefusal' => $passkeyRefusal,
            'signOutNotFinished' => $this->feedback->kept(self::SIGN_OUT_NOT_FINISHED) !== null,
            'passkeyOptions' => $options === null ? null : json_encode($options, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ])->render(), $status);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
