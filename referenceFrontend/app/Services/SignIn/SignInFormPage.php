<?php

declare(strict_types=1);

namespace App\Services\SignIn;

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
 */
final readonly class SignInFormPage
{
    /**
     * @param  SignInFlow  $signIn  The passkey's challenge.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private SignInFlow $signIn,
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
            'passkeyOptions' => $options === null ? null : json_encode($options, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ])->render(), $status);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
