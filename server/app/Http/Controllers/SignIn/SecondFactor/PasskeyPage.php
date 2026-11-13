<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\SignIn\SignInFactor;
use App\Http\Controllers\SignIn\SignInPageController;
use App\Http\Requests\SignInPages\SecondFactor\NewPasskeyRequest;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignInPages\SignIns;
use App\Support\Refusal;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\SecondFactorPages\KeptInBrowser;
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
 * Registering a passkey or security key (docs/design.md SEC-2, D117, D170): the page hands the
 * registration's options to the pages' one script, which asks the browser to make the credential and
 * sends it back in the form, with what the person calls it.
 *
 * The options are made each time the page is drawn, for the person, leaving out what they have
 * registered already, and kept in the browser's server-side session for their one answer. Once the
 * passkeys library has verified and stored the credential, it counts as the second factor proven in the
 * browser's sign-in session, and the person's new recovery codes are shown, once.
 */
final readonly class PasskeyPage extends SignInPageController
{
    /** The name the registration's options are kept under. */
    private const string STEP = 'register';

    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SignIns  $signIns  The browser's sign-in.
     * @param  SecondFactorService  $factors  Registers the passkey.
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
     * The page, while a registration waits in this browser.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    public function show(Request $request): Response|RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        if (! WaitingSetUp::passkeyWaits($request->session(), $session, $this->now())) {
            return $this->onTo(SecondFactorPagesAddresses::FACTORS);
        }
        $ceremony = $this->factors->beginPasskey($session->person);
        KeptInBrowser::keepCeremony($request->session(), self::STEP, $ceremony->kept);

        return $this->page('signIn.secondFactor.passkey', [
            'options' => json_encode($ceremony->forBrowser, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'script' => SecondFactorPagesAddresses::PASSKEY_SCRIPT,
        ]);
    }

    /**
     * Register the credential the browser made.
     *
     * @param  NewPasskeyRequest  $form  What the person calls it, and the browser's credential.
     */
    public function register(NewPasskeyRequest $form): RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        if (! WaitingSetUp::passkeyWaits($form->session(), $session, $this->now())) {
            return $this->onTo(SecondFactorPagesAddresses::FACTORS);
        }
        $kept = KeptInBrowser::takeCeremony($form->session(), self::STEP) ?? '';
        $setUp = $this->database->transaction(function () use ($session, $form, $kept): FactorSetUp|Refusal {
            $setUp = $this->factors->registerPasskey($session->person, $form->name(), $kept, $form->answer());
            if ($setUp instanceof FactorSetUp) {
                $this->sessions->prove($session, SignInFactor::PasskeyOrSecurityKey);
            }

            return $setUp;
        });
        if ($setUp instanceof Refusal) {
            return $this->backTo(SecondFactorPagesAddresses::PASSKEY, $setUp->fields !== [] ? $setUp->fields : ['passkey' => $setUp->message], ['name' => $form->name()]);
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
