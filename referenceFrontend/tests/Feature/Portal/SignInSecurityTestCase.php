<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use Illuminate\Contracts\Session\Session;
use Illuminate\Session\EncryptedStore;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\MemoryLogger;

/**
 * The base of the tests of the portal's pages for a person's own password and sign-in address
 * (App\Http\Controllers\Portal\SignInSecurity): a member signed in, the answers of `readSignInSecurity`
 * and `beginFreshProof` as the contract gives them, the log kept in memory, and the reads that show a
 * secret sent on was kept nowhere: not in the session's entry as stored, the log or a page.
 */
abstract class SignInSecurityTestCase extends PortalTestCase
{
    /** The proof's id `beginFreshProof` answers. */
    protected string $proofId;

    /** The log the frontend writes to. */
    protected MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->proofId = A::id('waitingProof');
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
    }

    /**
     * Script how the member signs in.
     *
     * @param  array<string, mixed>  $fields  Fields of the answer in place of the defaults.
     */
    protected function scriptSecurity(array $fields = []): void
    {
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/signInSecurity', 200, [
            'signInAddress' => 'member@example.org',
            'hasPassword' => true,
            'leastPasswordLength' => 12,
            'suggestedPasswordLength' => 16,
            'signInAddressChangeWaitsUntil' => null,
            ...$fields,
        ]);
    }

    /**
     * Script the proof the page begins.
     *
     * @param  list<string>  $ways  The ways it offers.
     * @param  array<string, mixed>  $fields  Fields of the answer in place of the defaults.
     */
    protected function scriptProof(array $ways = ['authenticatorCode', 'recoveryCode'], array $fields = []): void
    {
        $this->api->answer('POST', '/api/v1/frontendProofs', 200, self::begunProof($this->proofId, $ways, $fields));
    }

    /**
     * A proof begun, as `beginFreshProof` answers it.
     *
     * @param  string  $id  Its id.
     * @param  list<string>  $ways  The ways it offers.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    protected static function begunProof(string $id, array $ways, array $fields = []): array
    {
        return [
            'id' => $id,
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
