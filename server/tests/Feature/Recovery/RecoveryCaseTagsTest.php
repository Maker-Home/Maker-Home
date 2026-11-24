<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The writes of a payment problem take its tag (docs/design.md API-26, PAY-9), the clock stopped: holding it,
 * releasing the hold and closing it are each refused without the tag, and from a tag another admin's hold moved
 * past, with no hold, release or closing written and no audit entry, and taken from the current one, answering
 * the case with its new tag. A weak tag and `*` are refused as malformed, and a personal token and an integration
 * key are held to it as a person is.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class RecoveryCaseTagsTest extends RecoveryTestCase
{
    use GuardedWrites;

    /** What an admin who reads and works the cases holds. */
    private const array ADMIN = [Permission::MoneyRecoveryCaseView, Permission::MoneyRecoveryCaseView, Permission::MoneyGraceExtensionDelete, Permission::MoneyGraceExtensionEdit, Permission::MoneyRecoveryCaseClose, Permission::MoneyRecoveryCaseEdit, Permission::MoneyRecoveryCaseHold, Permission::MoneyRecoveryCaseRelease, Permission::MoneyRecoveryCaseSendReminder, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView, Permission::MessagesMessageView];

    /** @var ?array<string, string> The headers of the admin who holds a case meanwhile. */
    private ?array $other = null;

    public function test_each_write_of_a_case_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        $this->freezeTime();
        [, $as] = $this->signedIn(self::ADMIN);

        $this->assertRefusedWithoutTag($this->writes(), $as);
        $this->assertStaleRefusedAndCurrentTaken($this->writes(), $as);
    }

    public function test_a_weak_tag_and_any_tag_are_refused_as_malformed(): void
    {
        $this->freezeTime();
        [, $as] = $this->signedIn(self::ADMIN);

        $this->assertWeakAndAnyRefused($this->writes()['closeRecoveryCase'], $as);
    }

    public function test_a_personal_token_and_an_integration_key_are_held_to_the_tag_as_a_person_is(): void
    {
        $this->freezeTime();
        [, $token] = $this->signedInWithPersonalToken(self::ADMIN, KeyActorChecks::withFactor($this->app, $this->people));

        $this->assertGuardedFor($this->writes()['holdRecoveryCase'], $token, 'A personal token');
        $this->assertGuardedFor($this->writes()['releaseRecoveryCase'], KeysAlone::headers(KeysAlone::make($this->app, $this->people, self::ADMIN)), 'An integration key');
    }

    /**
     * Each guarded write of a case, on a case of its own.
     *
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed}>
     */
    private function writes(): array
    {
        $other = $this->other ??= $this->signedIn(self::ADMIN)[1];
        $open = fn (): string => '/api/v1/recoveryCases/'.$this->openCase($this->ledgerRows->invoice($this->people->person(), [1500], InvoiceLineType::Donation, forId: $this->unknownId()->value), null)->public_id;
        $held = function () use ($open, $other): string {
            $read = $open();
            $this->callOperationFromRead('POST', $read.'/hold', ['reason' => 'A hardship.'], $other)->assertStatus(200);

            return $read;
        };
        $holdAgain = function (string $read) use ($other): void {
            $this->callOperationFromRead('POST', $read.'/hold', ['reason' => 'Asked for time '.bin2hex(random_bytes(3))], $other)->assertStatus(200);
        };
        $stored = static function (string $read): array {
            $id = DB::table('recovery_cases')->where('public_id', basename($read))->value('id');

            return [
                DB::table('recovery_holds')->where('recovery_case_id', $id)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
                DB::table('recovery_closures')->where('recovery_case_id', $id)->count(),
            ];
        };
        $write = fn (string $method, string $tail, ?array $body = null): \Closure => fn (string $read, array $headers): TestResponse => $this->callOperation($method, $read.$tail, $body, $headers);

        return [
            'holdRecoveryCase' => ['record' => $open, 'write' => $write('POST', '/hold', ['reason' => 'Promised to pay.']), 'meanwhile' => $holdAgain, 'stored' => $stored],
            'releaseRecoveryCase' => ['record' => $held, 'write' => $write('POST', '/release'), 'meanwhile' => $holdAgain, 'stored' => $stored],
            'closeRecoveryCase' => ['record' => $open, 'write' => $write('POST', '/close', ['reason' => 'Written off.']), 'meanwhile' => $holdAgain, 'stored' => $stored],
        ];
    }
}
