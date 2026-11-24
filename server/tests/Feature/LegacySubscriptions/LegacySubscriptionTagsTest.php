<?php

declare(strict_types=1);

namespace Tests\Feature\LegacySubscriptions;

use App\Enums\Catalogue\Permission;
use App\Models\LegacySubscriptions\HeldPayment;
use App\Services\Memberships\MembershipDays;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The writes of subscriptions a payment company runs itself take their record's tag (docs/design.md API-26,
 * MIG-32): linking a subscription to a membership and recording its end take the subscription's, and assigning
 * a held payment takes the held payment's. Each is refused without it and from a tag another's change moved
 * past, with nothing written and no audit entry, and taken from the current one, answering its record with its
 * new tag. A weak tag and `*` are refused as malformed, and a personal token and an integration key are held
 * to it as a person is. The records are made first, since making a member moves the clock to a billing day,
 * and the callers sign in after.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class LegacySubscriptionTagsTest extends LegacySubscriptionsTestCase
{
    use GuardedWrites;

    /** What the admin who makes each write holds. */
    private const array ADMIN = [Permission::MoneyLegacySubscriptionCreate, Permission::MoneyLegacySubscriptionEdit, Permission::MoneyLegacySubscriptionEnd, Permission::MoneyLegacySubscriptionView, Permission::MoneyHeldPaymentView, Permission::MoneyHeldPaymentAssign, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView];

    /** @var array<string, list<array{read: string, membershipId: string}>> The records made ahead, by write, each taken once. */
    private array $made = [];

    /** @var list<string> Memberships made ahead to link a subscription to, each taken once. */
    private array $spare = [];

    public function test_each_write_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        $this->makeAhead(2);
        [, $as] = $this->signedIn(self::ADMIN);
        $this->reauthentications->given = true;

        $this->assertRefusedWithoutTag($this->writes(), $as);
        $this->assertStaleRefusedAndCurrentTaken($this->writes(), $as);
    }

    public function test_a_weak_tag_and_any_tag_are_refused_and_a_token_and_a_key_are_held_to_the_tag_as_a_person_is(): void
    {
        $this->makeAhead(3);
        [, $as] = $this->signedIn(self::ADMIN);
        [, $token] = $this->signedInWithPersonalToken(self::ADMIN, KeyActorChecks::withFactor($this->app, $this->people));
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, self::ADMIN));
        $this->reauthentications->given = true;

        $this->assertWeakAndAnyRefused($this->writes()['endLegacySubscription'], $as);
        $this->assertGuardedFor($this->writes()['endLegacySubscription'], $token, 'A personal token');
        $this->assertGuardedFor($this->writes()['assignHeldPayment'], $key, 'An integration key');
    }

    /**
     * Each guarded write, on a record made ahead.
     *
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed}>
     */
    private function writes(): array
    {
        $taken = [];
        $take = function (string $write) use (&$taken): string {
            $made = array_shift($this->made[$write]);
            $this->assertNotNull($made, "A record of {$write} is made ahead.");
            $taken[$made['read']] = $made['membershipId'];

            return $made['read'];
        };
        $relinked = function (string $read): void {
            [, $other] = $this->signedIn(self::ADMIN);
            $this->callOperation('PUT', $read.'/membership', ['membershipId' => $this->spareMembership()], $this->withTagOf($read, $other))->assertStatus(200);
        };
        $subscriptionRow = static fn (string $read): array => (array) DB::table('legacy_subscriptions')->where('public_id', basename($read))->first();
        $yesterday = MembershipTermDays::after($this->app->make(MembershipDays::class)->today(), -1);

        return [
            'setLegacySubscriptionMembership' => [
                'record' => fn (): string => $take('setLegacySubscriptionMembership'),
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read.'/membership', ['membershipId' => $this->spareMembership()], $headers),
                'meanwhile' => $relinked,
                'stored' => $subscriptionRow,
            ],
            'endLegacySubscription' => [
                'record' => fn (): string => $take('endLegacySubscription'),
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $read.'/end', ['endedOn' => $yesterday, 'note' => 'Seen canceled at the company.'], $headers),
                'meanwhile' => $relinked,
                'stored' => $subscriptionRow,
            ],
            'assignHeldPayment' => [
                'record' => fn (): string => $take('assignHeldPayment'),
                'write' => function (string $read, array $headers) use (&$taken): TestResponse {
                    return $this->callOperation('POST', $read.'/assign', ['membershipId' => $taken[$read]], [...$headers, 'Idempotency-Key' => 'assign-'.$this->unknownId()->value]);
                },
                // What the payment company said of the payer, as a later report of it brings.
                'meanwhile' => function (string $read): void {
                    DB::transaction(function () use ($read): void {
                        $held = $this->stored(HeldPayment::class)->where('public_id', basename($read))->firstOrFail();
                        $held->payer_email = 'reported-'.$this->ids->next()->value.'@example.org';
                        $held->save();
                    });
                },
                'stored' => static fn (string $read): array => [(array) DB::table('held_payments')->where('public_id', basename($read))->first(), DB::table('payments')->count()],
            ],
        ];
    }

    /**
     * Make the records of each write ahead: a member whose subscription paid three days ago, and a payment
     * held because it matches nobody, beside a member it may be given to; and a spare membership to link to.
     *
     * @param  int  $each  How many of each.
     */
    private function makeAhead(int $each): void
    {
        $days = $this->app->make(ClockInterface::class);
        for ($i = 0; $i < $each; $i++) {
            foreach (['setLegacySubscriptionMembership', 'endLegacySubscription'] as $write) {
                ['membership' => $membership, 'email' => $email] = $this->member();
                $key = 'I-SUB-TAG-'.$this->ids->next()->value;
                $this->send($this->paymentReport($key, 'PAY-'.$this->ids->next()->value, 2500, $email, $days->now()->modify('-3 days')));
                $this->made[$write][] = ['read' => '/api/v1/legacySubscriptions/'.$this->subscription($key)->public_id, 'membershipId' => $membership->public_id];
            }
            ['membership' => $membership] = $this->member();
            $reference = 'PAY-HELD-'.$this->ids->next()->value;
            $this->send($this->paymentReport('I-SUB-HELD-'.$this->ids->next()->value, $reference, 2500, 'nobody-'.$this->ids->next()->value.'@example.org'));
            $this->made['assignHeldPayment'][] = ['read' => '/api/v1/heldPayments/'.$this->stored(HeldPayment::class)->where('payment_reference', $reference)->sole()->public_id, 'membershipId' => $membership->public_id];
        }
        for ($i = 0; $i < 4 * $each; $i++) {
            $this->spare[] = $this->member()['membership']->public_id;
        }
        $this->freezeTime();
    }

    /**
     * A membership made ahead to link a subscription to.
     */
    private function spareMembership(): string
    {
        $spare = array_shift($this->spare);
        $this->assertNotNull($spare, 'A spare membership is made ahead.');

        return $spare;
    }
}
