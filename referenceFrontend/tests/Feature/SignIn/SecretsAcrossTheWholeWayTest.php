<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\ApiClient\PermissionKey;
use App\Services\Admin\Reauthentications;
use App\Services\Api\BrowserHandle;
use Illuminate\Session\EncryptedStore;
use Illuminate\Support\Facades\Http;
use Psr\Log\LoggerInterface;
use Tests\Feature\Admin\AdminTestCase;
use Tests\Support\MemoryLogger;

/**
 * One browser goes the whole way through the frontend's own pages (docs/design.md LOG-3, SEC-19, D199,
 * D200): an admin signs in on the form, gives a second factor on the step page, confirms an action in
 * the dialog, and changes their password on the security page. Every value they typed, and the one-time
 * code the server gave, is then looked for in the session's entry as stored and in the log, and is in
 * neither. Debug is on, as on a development machine.
 */
final class SecretsAcrossTheWholeWayTest extends AdminTestCase
{
    private const string ADDRESS = 'admin@example.org';

    private const string PASSWORD = 'thePasswordTypedOnTheForm';

    private const string STEP_CODE = '864209';

    private const string ONE_TIME_CODE = 'theOneTimeCodeTheServerGave';

    private const string DIALOG_CODE = '531975';

    private const string PASSWORD_IN_USE = 'thePasswordInUseTypedTwice';

    private const string NEW_PASSWORD = 'theNewPasswordChosenOnThePage';

    private const string PAGE_CODE = '246813';

    private const string HANDLE = 'aBrowserHandleOfFortyLettersAndDigits123';

    private const string SIGNED_IN_HANDLE = 'theSignedInBrowserHandleOfFortyLetters12';

    private const string REAUTHENTICATION = 'ProofProofProofProof01';

    private const string PASSWORD_REAUTHENTICATION = 'PasswordProofPassword1';

    private const string SUSPENSION = '/api/v1/people/'.self::OTHER.'/suspend';

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string ACTION = '/admin/people/'.self::OTHER.'/suspension';

    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => true]);
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
    }

    public function test_nothing_typed_on_the_way_from_the_form_to_a_new_password_is_kept_in_the_session_or_the_log(): void
    {
        Http::fake(['https://api.mh.test/oauth/token' => Http::response(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'personToken', 'refresh_token' => 'renewalValue'])]);
        $this->api->answer('POST', '/api/v1/frontendSignIns/passwords', 200, ['state' => 'secondFactorNeeded']);
        $this->api->answer('POST', '/api/v1/frontendSignIns/secondFactorSteps', 200, ['state' => 'secondFactorNeeded', 'ways' => ['authenticatorCode', 'recoveryCode'], 'passkeyOptions' => null, 'elsewhere' => false]);
        $this->api->answerWithHeaders('POST', '/api/v1/frontendSignIns/secondFactorAnswers', 200, ['state' => 'signedIn'], ['MH-Browser-Session' => self::SIGNED_IN_HANDLE]);
        $this->api->answer('POST', '/api/v1/frontendSignIns/codes', 200, ['code' => self::ONE_TIME_CODE, 'secondFactorSetUpDue' => false]);

        $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)
            ->post('/signIn/password', ['address' => self::ADDRESS, 'password' => self::PASSWORD])
            ->assertRedirect('/signIn/secondFactor?step=signIn');
        $this->get('/signIn/secondFactor?step=signIn')->assertOk()->assertSee('data-testid="secondFactorStep"', false);
        $this->post('/signIn/secondFactor', ['step' => 'signIn', 'way' => 'authenticatorCode', 'answer' => self::STEP_CODE])->assertRedirect('/signIn/finish');
        $this->get('/signIn/finish')->assertRedirect('/portal');
        $this->assertSame(['step' => 'signIn', 'way' => 'authenticatorCode', 'answer' => self::STEP_CODE], $this->api->callsTo('POST', '/api/v1/frontendSignIns/secondFactorAnswers')[0]['body']);

        $this->signedInAdmin();
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER));
        $this->api->answer('POST', self::SUSPENSION, 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, [
            'id' => self::REAUTHENTICATION,
            'etag' => '"r6395393e688c3408835d7aea380ff8ac"', 'action' => 'Suspend a person.', 'records' => [], 'ways' => ['authenticatorCode'],
            'passwordInUse' => true, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes'),
        ]);
        $this->api->answer('POST', '/api/v1/frontendReauthentications/'.self::REAUTHENTICATION.'/answers', 204);
        $this->api->answer('POST', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));

        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG])->assertRedirect(self::PAGE);
        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="confirmDialog"', false);
        $this->from(self::PAGE)->post(self::ACTION, [
            Reauthentications::STATE_FIELD => $this->waitingState(),
            Reauthentications::WAY_FIELD => 'authenticatorCode',
            Reauthentications::ANSWER_FIELD => self::DIALOG_CODE,
            Reauthentications::PASSWORD_IN_USE_FIELD => self::PASSWORD_IN_USE,
        ])->assertSessionHas('admin.done');
        $this->assertSame(['reason' => 'Left the door propped open.'], $this->api->callsTo('POST', self::SUSPENSION)[1]['body']);

        $this->api->answer('GET', '/api/v1/people/'.self::ME.'/signInSecurity', 200, [
            'etag' => '"r25df69435d161f30ef04a98dc15bfcae"',
            'signInAddress' => self::ADDRESS, 'hasPassword' => true, 'minPasswordLength' => 12, 'suggestedPasswordLength' => 16, 'signInAddressChangeWaitsUntil' => null,
        ]);
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, [
            'id' => self::PASSWORD_REAUTHENTICATION,
            'etag' => '"r8564bdd2f43a2fa1920271c74d54a438"', 'action' => 'Change your password.', 'records' => [], 'ways' => ['authenticatorCode', 'recoveryCode'],
            'passwordInUse' => true, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes'),
        ]);
        $this->api->answer('POST', '/api/v1/frontendReauthentications/'.self::PASSWORD_REAUTHENTICATION.'/answers', 204);
        $this->api->answer('PUT', '/api/v1/people/'.self::ME.'/password', 204);

        $this->get('/portal/security/password')->assertOk()->assertSee('data-testid="passwordForm"', false);
        $this->from('/portal/security/password')->post('/portal/security/password', [
            'reauthenticationId' => self::PASSWORD_REAUTHENTICATION,
            'ways' => ['authenticatorCode', 'recoveryCode'],
            'password' => self::NEW_PASSWORD,
            'passwordInUse' => self::PASSWORD_IN_USE,
            'code' => self::PAGE_CODE,
            'recoveryCode' => '',
        ])->assertRedirect('http://localhost/portal/security/signIn');
        $this->assertSame(['password' => self::NEW_PASSWORD], $this->api->callsTo('PUT', '/api/v1/people/'.self::ME.'/password')[0]['body']);

        $this->assertKeptNowhere([self::PASSWORD, self::STEP_CODE, self::ONE_TIME_CODE, self::DIALOG_CODE, self::PASSWORD_IN_USE, self::NEW_PASSWORD, self::PAGE_CODE, self::HANDLE, self::SIGNED_IN_HANDLE]);
    }

    /**
     * Who the token the sign-in exchanged belongs to, as the API answers it: an admin who may suspend a
     * person. The grant itself is the one the finish put in the session.
     */
    private function signedInAdmin(): void
    {
        $this->api->always('GET', '/api/v1/tokens/current', 200, [
            'etag' => '"r53af3ae56ea0b195982e1d245a374665"',
            'person' => ['id' => self::ME, 'etag' => '"r96fc68481c8b71caee1da46f6b41bac3"', 'name' => 'Sample Person'], 'signInAddress' => null, 'permissionsHeld' => [PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate->value, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView->value], 'clientId' => 'ClientClientClientCli01', 'personalTokenId' => null, 'scopes' => ['everything'],
            'issuedAt' => self::at('-1 minute'), 'expiresAt' => self::at('+10 minutes'), 'signInSessionId' => 'SessionSessionSession01',
            'factors' => [], 'rolePowersLive' => true, 'rolePowersUntil' => null, 'teaching' => false, 'schedulesClasses' => false, 'onFamilyAccount' => false, 'member' => false, 'hasPhoto' => false, 'photoKeptAt' => null,
        ]);
        $this->api->always('GET', '/api/v1/people/'.self::ME, 200, self::person(self::ME));
    }

    /**
     * The state the suspension waits under for its reauthentication.
     */
    private function waitingState(): string
    {
        $waiting = session(Reauthentications::SESSION_KEY);
        $this->assertIsArray($waiting);
        $state = array_key_first($waiting);
        $this->assertIsString($state);

        return $state;
    }

    /**
     * None of the values is in the session's entry as stored, in the session, or in the log, its
     * contexts and any exception in them included.
     *
     * @param  list<string>  $values  The values.
     */
    private function assertKeptNowhere(array $values): void
    {
        $session = $this->app->make('session.store');
        $this->assertInstanceOf(EncryptedStore::class, $session);
        $stored = $session->getHandler()->read($session->getId());
        $entry = $stored === false || $stored === '' ? '' : $session->getEncrypter()->decrypt($stored);
        $this->assertIsString($entry);
        $logged = print_r(array_map(static fn (array $entry): array => [$entry['message'], array_map(static fn (mixed $value): mixed => $value instanceof \Throwable ? $value->getMessage().print_r($value->getTrace(), true) : $value, $entry['context'])], $this->log->entries()), true);
        foreach ($values as $value) {
            $this->assertStringNotContainsString($value, $entry, 'Not in the session as stored.');
            $this->assertStringNotContainsString($value, (string) json_encode($session->all()), 'Not in the session.');
            $this->assertStringNotContainsString($value, $logged, 'Not in the log.');
        }
    }
}
