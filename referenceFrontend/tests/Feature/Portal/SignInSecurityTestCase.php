<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use Illuminate\Contracts\Session\Session;
use Illuminate\Session\EncryptedStore;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\MemoryLogger;

/**
 * The base of the tests of the portal's pages for how a person signs in
 * (App\Http\Controllers\Portal\SignInSecurity): a member signed in, the answers of `readSignInSecurity`,
 * `readSecondFactors` and `beginReauthentication` as the contract gives them, the log kept in memory, and
 * the reads that show a secret sent on was kept nowhere: not in the session's entry as stored, the log or
 * a page.
 */
abstract class SignInSecurityTestCase extends PortalTestCase
{
    /** The reauthentication's id `beginReauthentication` answers. */
    protected string $reauthenticationId;

    /** The log the frontend writes to. */
    protected MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->reauthenticationId = A::id('waitingReauthentication');
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
    }

    /**
     * Script how the member signs in, and, whenever they are read and nothing else is scripted for them,
     * no second factor and no set-up due.
     *
     * @param  array<string, mixed>  $fields  Fields of the answer in place of the defaults.
     */
    protected function scriptSecurity(array $fields = []): void
    {
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/signInSecurity', 200, [
            'etag' => '"rdcb09780d1ed90449836c53313315430"',
            'signInAddress' => 'member@example.org',
            'hasPassword' => true,
            'minPasswordLength' => 12,
            'suggestedPasswordLength' => 16,
            'signInAddressChangeWaitsUntil' => null,
            ...$fields,
        ]);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/secondFactors', 200, self::factors([], [], 0));
    }

    /**
     * The person's second factors as `readSecondFactors` answers them.
     *
     * @param  list<array<string, mixed>>  $apps  Their authenticator apps.
     * @param  list<array<string, mixed>>  $passkeys  Their passkeys and security keys.
     * @param  int  $unused  How many recovery codes they have left.
     * @param  bool  $setUpDue  Whether a set-up is due.
     * @return array<string, mixed>
     */
    protected static function factors(array $apps, array $passkeys, int $unused, bool $setUpDue = false): array
    {
        return ['etag' => '"r3b6c3af503a0aa87100350cd00e492cf"', 'authenticators' => $apps, 'passkeys' => $passkeys, 'unusedRecoveryCodes' => $unused, 'setUpDue' => $setUpDue];
    }

    /**
     * Script the reauthentication the page begins.
     *
     * @param  list<string>  $ways  The ways it offers.
     * @param  array<string, mixed>  $fields  Fields of the answer in place of the defaults.
     */
    protected function scriptReauthentication(array $ways = ['authenticatorCode', 'recoveryCode'], array $fields = []): void
    {
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, self::begunReauthentication($this->reauthenticationId, $ways, $fields));
    }

    /**
     * A reauthentication begun, as `beginReauthentication` answers it.
     *
     * @param  string  $id  Its id.
     * @param  list<string>  $ways  The ways it offers.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    protected static function begunReauthentication(string $id, array $ways, array $fields = []): array
    {
        return [
            'id' => $id,
            'etag' => '"r32feec7510a7b42b1f6047fcf4a5fd31"',
            'action' => 'Change your password.',
            'records' => [],
            'ways' => $ways,
            'passwordInUse' => true,
            'passkeyOptions' => null,
            'elsewhere' => false,
            'expiresAt' => A::MOMENT,
            ...$fields,
        ];
    }

    /**
     * Assert that a value sent on was kept in neither the session's entry as stored nor the log.
     *
     * @param  list<string>  $values  The values.
     */
    protected function assertKeptNowhere(array $values): void
    {
        $session = $this->app->make(Session::class);
        $this->assertInstanceOf(EncryptedStore::class, $session);
        $stored = $session->getHandler()->read($session->getId());
        $entry = $stored === false || $stored === '' ? '' : $session->getEncrypter()->decrypt($stored);
        $this->assertIsString($entry);
        $logged = (string) json_encode($this->log->entries());
        foreach ($values as $value) {
            $this->assertStringNotContainsString($value, $entry, 'Not in the session as stored.');
            $this->assertStringNotContainsString($value, (string) json_encode($session->all()), 'Not in the session.');
            $this->assertStringNotContainsString($value, $logged, 'Not in the log.');
        }
    }
}
