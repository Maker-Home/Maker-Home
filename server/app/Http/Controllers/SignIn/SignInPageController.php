<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Http\Middleware\SignInPages\LimitSignInPage;
use App\Services\SignInPages\PasswordChecks;
use App\Support\Api\FailedResponse;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The base of the sign-in pages' controllers (docs/design.md API-13): a page is drawn from a Blade view
 * under `resources/views/signIn`, and a form that has done its work sends the browser on with a 303, so
 * a reload never sends the form again. A form sent back with what was wrong is a failure of the call.
 */
abstract readonly class SignInPageController
{
    /** Where the word that a password was too short is flashed, for the layout to offer the reset link. */
    public const string TOO_SHORT_KEY = 'signInPages.passwordTooShort';

    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     */
    public function __construct(
        protected Factory $views,
        protected Redirector $redirect,
    ) {}

    /**
     * A page.
     *
     * @param  view-string  $view  The view's name, under `signIn.`.
     * @param  array<string, mixed>  $data  What it shows.
     * @param  int  $status  The answer's status.
     */
    protected function page(string $view, array $data = [], int $status = 200): Response
    {
        return new Response($this->views->make($view, $data), $status, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    /**
     * Send the browser on to an address, as the answer to a form.
     *
     * @param  string  $address  A path on the server, or a client's registered address.
     */
    protected function onTo(string $address): RedirectResponse
    {
        return $this->redirect->to($address, 303);
    }

    /**
     * Send the browser back to a form with what was wrong, and mark the call as a failure, which the
     * page's limit counts against its source ({@see LimitSignInPage}): a wrong password, a wrong code and
     * a form with faults are each what a guesser gets.
     *
     * @param  string  $address  The form's page.
     * @param  array<string, string>  $errors  What was wrong, by field.
     * @param  array<string, string>  $kept  What the person typed that the form shows again, by field.
     */
    protected function backTo(string $address, array $errors, array $kept = []): RedirectResponse
    {
        FailedResponse::mark($this->redirect->getUrlGenerator()->getRequest());

        return $this->redirect->to($address, 303)->withErrors($errors)->withInput($kept);
    }

    /**
     * Send the browser back to a form whose right password is too short to count now (R99): it says so
     * and offers the link that sets a new one.
     *
     * @param  string  $address  The form's page.
     * @param  string  $field  The form's field for the password.
     * @param  array<string, string>  $kept  What the person typed that the form shows again, by field.
     */
    protected function tooShort(string $address, string $field, array $kept = []): RedirectResponse
    {
        return $this->backTo($address, [$field => PasswordChecks::TOO_SHORT], $kept)->with(self::TOO_SHORT_KEY, true);
    }
}
