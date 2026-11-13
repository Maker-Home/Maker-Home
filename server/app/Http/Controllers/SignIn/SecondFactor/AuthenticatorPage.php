<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\SignIn\SignInFactor;
use App\Http\Controllers\SignIn\SignInPageController;
use App\Http\Requests\SignInPages\SecondFactor\NewAuthenticatorRequest;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignInPages\SignIns;
use App\Support\Refusal;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\SecondFactorPages\KeptInBrowser;
use App\Support\SecondFactorPages\QrCodeSvg;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SecondFactorPages\WaitingSetUp;
use App\Support\SignInPages\SignInPagesAddresses;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\Factory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;
use Psr\Clock\ClockInterface;

/**
 * Setting up an authenticator app (docs/design.md SEC-2, D170): the page shows the new secret, as text
 * and as a QR code the server draws, and takes the first code the app makes from it.
 *
 * The secret is shown only in the browser that began the set-up, while it waits there; nothing is stored
 * and nothing counts until the first code is confirmed. Once it is, the app is set up, the code counts as
 * the second factor proven in the browser's sign-in session, the secret leaves the browser's session,
 * and the person's new recovery codes are shown, once.
 */
final readonly class AuthenticatorPage extends SignInPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SignIns  $signIns  The browser's sign-in.
     * @param  SecondFactorService  $factors  Sets the app up.
     * @param  ClockInterface  $clock  The time now.
     * @param  ConnectionInterface  $database  The transaction it is set up and proven in.
     * @param  SignInSessions  $sessions  Records the factor as proven in the browser's session.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private SignIns $signIns,
        private SecondFactorService $factors,
        private ClockInterface $clock,
        private ConnectionInterface $database,
        private SignInSessions $sessions,
    ) {
        parent::__construct($views, $redirect);
    }

    /**
     * The page, while a set-up waits in this browser.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    public function show(Request $request): Response|RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        $waiting = WaitingSetUp::authenticatorOf($request->session(), $session, $this->now());
        if ($waiting === null) {
            return $this->onTo(SecondFactorPagesAddresses::FACTORS);
        }

        return $this->page('signIn.secondFactor.authenticator', [
            'secret' => implode(' ', str_split($waiting->secret, 4)),
            'qrCode' => QrCodeSvg::of($waiting->setUpAddress, 'A QR code for your authenticator app to scan')->markup,
        ]);
    }

    /**
     * Confirm the app with its first code.
     *
     * @param  NewAuthenticatorRequest  $form  What the person calls it, and the code.
     */
    public function confirm(NewAuthenticatorRequest $form): RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        $waiting = WaitingSetUp::authenticatorOf($form->session(), $session, $this->now());
        if ($waiting === null) {
            return $this->onTo(SecondFactorPagesAddresses::FACTORS);
        }
        $setUp = $this->database->transaction(function () use ($session, $form, $waiting): FactorSetUp|Refusal {
            $setUp = $this->factors->setUpAuthenticator($session->person, $form->name(), $waiting->secret, $form->code());
            if ($setUp instanceof FactorSetUp) {
                $this->sessions->prove($session, SignInFactor::AuthenticatorCode);
            }

            return $setUp;
        });
        if ($setUp instanceof Refusal) {
            return $this->backTo(SecondFactorPagesAddresses::AUTHENTICATOR, $setUp->fields !== [] ? $setUp->fields : ['code' => $setUp->message], ['name' => $form->name()]);
        }
        WaitingSetUp::forget($form->session());
        KeptInBrowser::keepRecoveryCodes($form->session(), $setUp->recoveryCodes);

        return $this->onTo(SecondFactorPagesAddresses::RECOVERY_CODES);
    }

    /**
     * The time now.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
