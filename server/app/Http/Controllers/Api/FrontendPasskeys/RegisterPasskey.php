<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendPasskeys;

use App\Http\Requests\FrontendPasskeys\RegisterPasskeyRequest;
use App\Http\Resources\FrontendPasskeys\RegisteredPasskey;
use App\Models\People\Person;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SecondFactorPages\PasskeySetUpFlows;
use App\Services\SignInPages\SignIns;
use App\Support\Refusal;

/**
 * Register the passkey or security key the browser made for the set-up waiting in it (docs/design.md
 * SEC-2, SEC-59, R274, API-13): the answer is verified for the frontend's own address and stored, the
 * passkey counts as the second factor proven in the browser's sign-in session, and the person's new
 * recovery codes are answered, this once, in place of any they had.
 *
 * It asks no reauthentication: the set-up waiting in this browser, begun with one, is the gate, named by the id
 * beginning it answered. Where none waits, where a newer set-up replaced the one named, so a tab left open
 * on an older set-up never uses up the newer one's options, its time past, registered already, or begun
 * on the password alone by a person who has a second
 * factor now, it is not found, and the set-up is begun again. An answer that does not verify is
 * malformed naming `passkey`, and the set-up is begun again for new options. It keeps its own
 * transactions, so the options' one use is claimed before the passkey is stored. Nothing is stored on a
 * refusal; an answer that never reached the caller leaves the passkey stored, its codes never seen.
 */
final readonly class RegisterPasskey
{
    /**
     * @param  PasskeySetUpFlows  $setUps  Registers the passkey.
     * @param  SignIns  $signIns  The sign-in session the browser is signed in to.
     * @param  SecondFactorService  $factors  The passkey stored, for its answer.
     */
    public function __construct(
        private PasskeySetUpFlows $setUps,
        private SignIns $signIns,
        private SecondFactorService $factors,
    ) {}

    /**
     * Register it.
     *
     * @param  RegisterPasskeyRequest  $request  The set-up, its name and the browser's credential.
     * @param  Person  $personId  The person the path named, whom the caller reaches: the caller.
     * @return RegisteredPasskey|Refusal A refusal with code `notFound` where no set-up waits for it, or
     *                                   `invalidArgument` naming `name` or `passkey`.
     *
     * @throws \LogicException When the browser is signed in to no session, which the first-party step never
     *                         lets through, or the passkey just stored cannot be read back.
     */
    public function __invoke(RegisterPasskeyRequest $request, Person $personId): RegisteredPasskey|Refusal
    {
        $session = $this->signIns->current() ?? throw new \LogicException('The first-party step lets a call with a token through only for a browser signed in to its session.');
        $setUp = $this->setUps->registered($request, $session, $request->name(), $request->answer(), $request->setUpId())->result;
        if ($setUp instanceof Refusal) {
            return $setUp;
        }
        $passkey = $this->factors->findPasskey($session->signedInPerson(), $setUp->id->value) ?? throw new \LogicException('A passkey just stored is read back.');

        return RegisteredPasskey::of($passkey, $this->factors->worksHere($passkey), $session->signedInPerson(), $setUp->recoveryCodes);
    }
}
