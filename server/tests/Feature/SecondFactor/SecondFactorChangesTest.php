<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactor;

use App\Contracts\NamedLock;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\SecondFactorStates;
use App\Contracts\RandomSource;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\Catalogue\HookName;
use App\Models\People\Person;
use App\Models\SecondFactor\Authenticator;
use App\Models\SecondFactor\Passkey;
use App\Models\SecondFactor\RecoveryCode;
use App\Services\SecondFactor\AuthenticatorSecrets;
use App\Services\SecondFactor\SecondFactorCheckService;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\Settings\StoredSecret;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Tests\ApiTestCase;
use Tests\Support\SecondFactor\ShortWaitLock;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * Changes to a person's second factors beyond setting one up (docs/design.md SEC-2, SEC-64, MEM-14): a
 * passkey removed as the last factor takes the recovery codes with it, an app's secret under a retired key
 * is encrypted again and still proves, an app's code is claimed by the part alone, and a merge keeps the
 * factors of the sign-in it keeps on the person kept and removes the other's.
 */
final class SecondFactorChangesTest extends SecondFactorTestCase
{
    public function test_removing_a_passkey_as_the_last_factor_takes_the_row_and_the_codes_into_the_trail_and_announces(): void
    {
        $person = $this->people->withSignIn();
        $setUp = $this->withPasskey($person);
        $passkey = (new Passkey)->newQuery()->where('public_id', $setUp->id->value)->firstOrFail();

        $this->factors->removePasskey($passkey);

        $this->assertFalse($this->factors->isSetUp($person));
        $this->assertSame(0, (new Passkey)->newQuery()->where('person_id', $person->id)->count());
        $this->assertSame(0, (new RecoveryCode)->newQuery()->where('person_id', $person->id)->count());
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $passkey->public_id)->where('action', 'deleted')->count());
        $this->assertSame([['personId' => $person->public_id, 'factor' => 'passkeyOrSecurityKey']], $this->announced(HookName::SecondFactorRemoved));
        $this->assertSame([], $this->checks->waysFor($person));
    }

    public function test_an_apps_secret_under_a_retired_key_is_found_encrypted_again_and_still_proves(): void
    {
        $retired = MasterKey::fromText('3:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $current = MasterKey::fromText('4:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $random = $this->app->make(RandomSource::class);
        $this->useKeyring(new Keyring($retired, [], $random));
        $setUp = $this->withAuthenticator();
        $id = $this->factors->authenticatorsOf($setUp['person'])[0]->public_id;
        $this->useKeyring(new Keyring($current, [$retired], $random));
        $store = $this->app->make(AuthenticatorSecrets::class);

        $found = array_map(static fn (StoredSecret $secret): string => $secret->id, iterator_to_array($store->underOldKeys(), false));
        $again = DB::transaction(static fn (): bool => $store->reencrypt(new StoredSecret($id, '')));

        $this->assertContains($id, $found);
        $this->assertTrue($again);
        $this->assertStringStartsWith('{enc:4.', (string) (new Authenticator)->newQuery()->where('public_id', $id)->value('encrypted_secret'));
        $this->assertNotContains($id, array_map(static fn (StoredSecret $secret): string => $secret->id, iterator_to_array($store->underOldKeys(), false)));
        $this->useKeyring(new Keyring($current, [], $random));
        $this->assertTrue($this->checks->checkCode($this->browserSession($setUp['person']), $this->codes->oathTotp($setUp['secret'], (int) $this->codes->getTimestamp() + 1)), 'The secret still proves under the current key alone.');
    }

    public function test_fortifys_checker_keeps_no_used_code_so_the_parts_own_claim_by_secret_is_the_one_guard(): void
    {
        $setUp = $this->withAuthenticator();
        $code = $this->codes->oathTotp($setUp['secret'], (int) $this->codes->getTimestamp() + 1);
        $checker = $this->app->make(TwoFactorAuthenticationProvider::class);

        $this->assertTrue($checker->verify($setUp['secret'], $code));
        $this->assertTrue($checker->verify($setUp['secret'], $code), 'Fortify notes no code, which it would note by the digits alone, for everyone.');
        $this->assertTrue($this->factors->codeMatches($setUp['person'], $code));
        $this->assertFalse($this->factors->codeMatches($setUp['person'], $code), 'The part claims each code once, for its own app.');
    }

    public function test_a_merge_keeping_the_merged_sign_in_moves_its_factors_and_removes_the_kept_persons_own(): void
    {
        [$kept, $keptApp] = $this->personWithFactors();
        [$merged, $mergedApp, $mergedDevice] = $this->personWithFactors();
        $mergedIds = $this->factorIdsOf($merged);
        $keptIds = $this->factorIdsOf($kept);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, $merged));

        $this->assertSame($mergedIds, $this->factorIdsOf($kept), 'The kept person has the factors of the sign-in kept.');
        $this->assertSame(['authenticators' => [], 'passkeys' => [], 'recoveryCodes' => 0], ApiTestCase::withoutTags($this->factorIdsOf($merged)));
        $this->assertSame(0, (new Authenticator)->newQuery()->whereIn('public_id', $keptIds['authenticators'])->count(), 'The kept person\'s own factors do not open the sign-in kept.');
        $this->assertSame(0, (new Passkey)->newQuery()->whereIn('public_id', $keptIds['passkeys'])->count());
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $mergedIds['authenticators'][0])->where('action', 'updated')->count(), 'The move is one change of the app; a code of it accepted later is another.');
        $this->assertFalse($this->factors->codeMatches($kept, $this->codes->oathTotp($keptApp, (int) $this->codes->getTimestamp() + 1)));
        $this->assertTrue($this->checks->checkCode($kept, $this->codes->oathTotp($mergedApp, (int) $this->codes->getTimestamp() + 1)));
        $challenge = $this->checks->beginPasskeyCheck($kept);
        $this->assertTrue($this->checks->checkPasskey($kept, $challenge->kept, $mergedDevice->answer($challenge->forBrowser)), 'The merged sign-in\'s key still proves, now for the person kept.');
    }

    public function test_a_merge_keeping_the_kept_sign_in_keeps_its_factors_and_removes_the_merged_persons(): void
    {
        [$kept, $keptApp] = $this->personWithFactors();
        [$merged] = $this->personWithFactors();
        $keptIds = $this->factorIdsOf($kept);
        $mergedIds = $this->factorIdsOf($merged);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, $kept));

        $this->assertSame($keptIds, $this->factorIdsOf($kept));
        $this->assertSame(['authenticators' => [], 'passkeys' => [], 'recoveryCodes' => 0], ApiTestCase::withoutTags($this->factorIdsOf($merged)));
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $mergedIds['passkeys'][0])->where('action', 'deleted')->count());
        $this->assertTrue($this->checks->checkCode($kept, $this->codes->oathTotp($keptApp, (int) $this->codes->getTimestamp() + 1)));
    }

    public function test_a_merge_waits_for_the_lock_of_the_persons_factors_and_with_it_held_elsewhere_changes_nothing(): void
    {
        [$kept] = $this->personWithFactors();
        [$merged] = $this->personWithFactors();
        $mergedIds = $this->factorIdsOf($merged);
        $keptIds = $this->factorIdsOf($kept);
        foreach ([SecondFactorService::class, SecondFactorStates::class, PersonMerger::class] as $holds) {
            $this->app->forgetInstance($holds);
        }
        $this->app->instance(NamedLock::class, new ShortWaitLock($this->app->make(NamedLock::class)));
        $holder = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $holder->beginTransaction();
        $holder->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))')->execute(['secondFactor.person.'.$merged->id]);

        try {
            $this->app->make(PersonMerger::class)->merge($kept, $merged, $merged);
            $this->fail('The merge waited for the lock and gave up.');
        } catch (\RuntimeException) {
        } finally {
            $holder->rollBack();
        }

        $this->assertSame($mergedIds, $this->factorIdsOf($merged), 'The merged person\'s factors were not moved.');
        $this->assertSame($keptIds, $this->factorIdsOf($kept), 'The kept person\'s were not removed.');
    }

    /**
     * A person with a sign-in, an authenticator app, a passkey and recovery codes.
     *
     * @return array{0: Person, 1: string, 2: SoftwareAuthenticator} The person, the app's secret and the key.
     */
    private function personWithFactors(): array
    {
        $made = $this->withAuthenticator();
        $device = new SoftwareAuthenticator(rtrim((string) config('app.url'), '/'));
        $this->withPasskey($made['person'], $device);

        return [$made['person'], $made['secret'], $device];
    }

    /**
     * Register a passkey for a person.
     *
     * @param  Person  $person  The person.
     * @param  ?SoftwareAuthenticator  $device  The key; a new one when null.
     */
    private function withPasskey(Person $person, ?SoftwareAuthenticator $device = null): FactorSetUp
    {
        $device ??= new SoftwareAuthenticator(rtrim((string) config('app.url'), '/'));
        $registration = $this->factors->beginPasskey($person);
        $setUp = $this->factors->registerPasskey($person, 'Key', $registration->kept, $device->register($registration->forBrowser));
        $this->assertInstanceOf(FactorSetUp::class, $setUp);

        return $setUp;
    }

    /**
     * The ids of a person's factors, and how many recovery codes they have.
     *
     * @param  Person  $person  The person.
     * @return array{authenticators: list<string>, passkeys: list<string>, recoveryCodes: int}
     */
    private function factorIdsOf(Person $person): array
    {
        return [
            'authenticators' => array_map(static fn (Authenticator $app): string => $app->public_id, $this->factors->authenticatorsOf($person)),
            'passkeys' => array_map(static fn (Passkey $key): string => $key->public_id, $this->factors->passkeysOf($person)),
            'recoveryCodes' => (new RecoveryCode)->newQuery()->where('person_id', $person->id)->count(),
        ];
    }

    /**
     * Encrypt and decrypt with another keyring from now on, in the part's services too.
     *
     * @param  Keyring  $keyring  The keyring.
     */
    private function useKeyring(Keyring $keyring): void
    {
        $this->app->instance(Keyring::class, $keyring);
        foreach ([SecondFactorService::class, AuthenticatorSecrets::class, SecondFactorStates::class, SecondFactorCheckService::class, SecondFactorChecks::class] as $made) {
            $this->app->forgetInstance($made);
        }
        $this->factors = $this->app->make(SecondFactorService::class);
        $this->checks = $this->app->make(SecondFactorChecks::class);
    }
}
