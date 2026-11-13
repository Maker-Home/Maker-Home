<?php

declare(strict_types=1);

namespace Tests\Unit\SignInPages;

use App\Enums\SignIn\SignInFactor;
use App\Support\PublicId;
use App\Support\SignInPages\SignInInProgress;
use Carbon\CarbonImmutable;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;

/**
 * A sign-in that a first factor began (docs/design.md SEC-2): it is kept in the browser's session as
 * plain values and read back whole, it begins only with a password or an emailed link, and a kept value
 * that is not one reads as none.
 */
final class SignInInProgressTest extends TestCase
{
    public function test_it_is_kept_and_read_back_and_forgotten(): void
    {
        $session = new Store('signIn', new ArraySessionHandler(10));
        $kept = new SignInInProgress(self::personId(), SignInFactor::EmailedLink, CarbonImmutable::now()->utc()->setMicrosecond(123456));

        $kept->keepIn($session);
        $read = SignInInProgress::of($session);
        SignInInProgress::forget($session);

        $this->assertNotNull($read);
        $this->assertSame('P3rsonSigningIn000000a', $read->personId->value);
        $this->assertSame(SignInFactor::EmailedLink, $read->firstFactor);
        $this->assertTrue($kept->provenAt->equalTo($read->provenAt));
        $this->assertNull(SignInInProgress::of($session));
    }

    public function test_a_second_factor_never_begins_one_and_a_value_that_is_not_one_reads_as_none(): void
    {
        $session = new Store('signIn', new ArraySessionHandler(10));
        $session->put('signInPages.inProgress', ['personId' => 'P3rsonSigningIn000000a', 'firstFactor' => 'authenticatorCode', 'provenAt' => CarbonImmutable::now()->format('Y-m-d\\TH:i:s.uP')]);

        $this->assertNull(SignInInProgress::of($session));
        $this->expectException(\InvalidArgumentException::class);
        new SignInInProgress(self::personId(), SignInFactor::AuthenticatorCode, CarbonImmutable::now());
    }

    /**
     * The id of the person signing in.
     */
    private static function personId(): PublicId
    {
        $id = PublicId::fromText('P3rsonSigningIn000000a');
        if (! $id instanceof PublicId) {
            throw new \LogicException('The sample id is a public id.');
        }

        return $id;
    }
}
