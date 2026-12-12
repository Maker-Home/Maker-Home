<?php

declare(strict_types=1);

namespace Tests\Feature\CheckoutGuard;

use App\Enums\Catalogue\Permission;
use App\Services\CheckoutGuard\CheckoutPauses;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An admin's pause and resume of public checkout take the tag of how checkout stands (docs/design.md API-26,
 * SEC-12, SEC-29), a record named by nothing of its own, read at `/api/v1/checkoutState`. Each is refused
 * without it and from a tag another admin's pause or resume moved past, with nothing written and no audit
 * entry, and taken from the current one, answering how checkout stands with its new tag. A weak tag and `*`
 * are refused as invalidArgument, and a personal token and an integration key are held to it as a person is.
 */
final class CheckoutGuardTagsTest extends MembershipsTestCase
{
    use GuardedWrites;

    /** What an admin of public checkout holds. */
    private const array ADMIN = [Permission::SystemCheckoutStatePause, Permission::SystemCheckoutStateResume];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        DB::transaction(function (): void {
            $this->pauses()->resume();
        });
    }

    public function test_a_pause_and_a_resume_are_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);

        $this->assertRefusedWithoutTag($this->writes(), $as);
        $this->assertStaleRefusedAndCurrentTaken($this->writes(), $as);
    }

    public function test_a_weak_tag_and_any_tag_are_refused_as_malformed(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);

        $this->assertWeakAndAnyRefused($this->writes()['pausePublicCheckout'], $as);
    }

    public function test_a_personal_token_and_an_integration_key_are_held_to_the_tag_as_a_person_is(): void
    {
        [, $token] = $this->signedInWithPersonalToken(self::ADMIN, KeyActorChecks::withFactor($this->app, $this->people));
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, self::ADMIN));

        $this->assertGuardedFor($this->writes()['pausePublicCheckout'], $token, 'A personal token');
        $this->assertGuardedFor($this->writes()['resumePublicCheckout'], $key, 'An integration key');
    }

    /**
     * The pause and the resume, each from how checkout stands when it is made.
     *
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed}>
     */
    private function writes(): array
    {
        $stored = static fn (): array => DB::table('checkout_pauses')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();

        return [
            'pausePublicCheckout' => [
                'record' => function (): string {
                    DB::transaction(function (): void {
                        $this->pauses()->resume();
                    });

                    return '/api/v1/checkoutState';
                },
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $read.'/pause', ['reason' => 'For the test of the tag.'], $headers),
                'meanwhile' => function (): void {
                    DB::transaction(fn (): object => $this->pauses()->pauseByHand('Another admin paused it.'));
                },
                'stored' => $stored,
            ],
            'resumePublicCheckout' => [
                'record' => function (): string {
                    DB::transaction(fn (): object => $this->pauses()->pauseByHand('Paused for the test of the tag.'));

                    return '/api/v1/checkoutState';
                },
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $read.'/resume', null, $headers),
                'meanwhile' => function (): void {
                    DB::transaction(function (): void {
                        $this->pauses()->resume();
                    });
                    $this->travel(1)->minutes();
                    DB::transaction(fn (): object => $this->pauses()->pauseByHand('Another admin paused it again.'));
                },
                'stored' => $stored,
            ],
        ];
    }

    /**
     * The pauses, as the part keeps them.
     */
    private function pauses(): CheckoutPauses
    {
        return $this->app->make(CheckoutPauses::class);
    }
}
