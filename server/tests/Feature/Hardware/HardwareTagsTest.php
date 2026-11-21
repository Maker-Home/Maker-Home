<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Hardware\AddHardwareRequest;
use App\Http\Requests\Hardware\ChangeHardwareRequest;
use App\Http\Requests\Hardware\SetHardwareCredentialTypesRequest;
use App\Http\Requests\Hardware\SetHardwareDemonstrationRequest;
use App\Http\Requests\Hardware\SetHardwareLocationRequest;
use App\Http\Requests\Hardware\SetHardwareScreenRequest;
use App\Http\Requests\Hardware\SetUpHardwareRequest;
use App\Http\Requests\Tools\CreateToolRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\IntegrationKeys\KeyActsTestCase;

/**
 * The writes of a piece of hardware take its tag (docs/design.md API-26, HW-1, HW-5, ACC-24), the clock
 * stopped: changing it, retiring it, revoking its key, setting and clearing where it is, setting what it
 * reads, what it shows and its demonstration, and clearing that, are each refused without the tag, and from
 * a tag another admin's change moved past, with nothing written and no audit entry, and taken from the
 * current one, answering the piece with its new tag. A weak tag and `*` are refused as malformed, and a
 * personal token and an integration key are held to it as a person is.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class HardwareTagsTest extends KeyActsTestCase
{
    use GuardedWrites;

    /** What an admin who reads and keeps hardware holds, with the tools it is located at. */
    private const array KEEPER = [Permission::AccessHardwareView, Permission::AccessHardwareManage, Permission::AccessToolView, Permission::AccessToolManage];

    /** @var ?array<string, string> The headers of the admin who adds the hardware and changes it meanwhile. */
    private ?array $other = null;

    /**
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [
            AddHardwareRequest::class, ChangeHardwareRequest::class, SetHardwareCredentialTypesRequest::class, SetHardwareDemonstrationRequest::class,
            SetHardwareLocationRequest::class, SetHardwareScreenRequest::class, SetUpHardwareRequest::class, CreateToolRequest::class,
        ];
    }

    public function test_each_write_of_a_piece_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->signedIn(self::KEEPER);

        $this->assertRefusedWithoutTag($this->writes(), $as);
        $this->assertStaleRefusedAndCurrentTaken($this->writes(), $as);
    }

    public function test_a_weak_tag_and_any_tag_are_refused_as_malformed(): void
    {
        [, $as] = $this->signedIn(self::KEEPER);

        $this->assertWeakAndAnyRefused($this->writes()['changeHardware'], $as);
    }

    public function test_a_personal_token_and_an_integration_key_are_held_to_the_tag_as_a_person_is(): void
    {
        [, $token] = $this->withPersonalToken(self::KEEPER);
        $key = ['MH-Integration-Key' => $this->key(self::KEEPER)->text->text()];

        $this->assertGuardedFor($this->writes()['setHardwareScreen'], $token, 'A personal token');
        $this->assertGuardedFor($this->writes()['setHardwareLocation'], $key, 'An integration key');
    }

    /**
     * Each guarded write of a piece of hardware, on a reader of its own.
     *
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed}>
     */
    private function writes(): array
    {
        $other = $this->other ??= $this->signedIn(self::KEEPER)[1];
        $reader = fn (): string => '/api/v1/hardware/'.$this->added($other)->json('hardware.id');
        $setUp = function () use ($other): string {
            $added = $this->added($other);
            $this->callOperation('POST', '/api/v1/hardwareKeys', ['code' => $added->json('setUp.code')])->assertStatus(201);

            return '/api/v1/hardware/'.$added->json('hardware.id');
        };
        $toolId = (string) $this->callOperation('POST', '/api/v1/tools', ['name' => 'Tool '.bin2hex(random_bytes(4))], $other)->assertStatus(201)->json('id');
        $located = function () use ($reader, $other, $toolId): string {
            $read = $reader();
            $this->callOperationFromRead('PUT', $read.'/location', ['type' => 'tool', 'id' => $toolId], $other)->assertStatus(200);

            return $read;
        };
        $rename = function (string $read) use ($other): void {
            $this->callOperationFromRead('PATCH', $read, ['name' => 'Renamed '.bin2hex(random_bytes(3))], $other)->assertStatus(200);
        };
        $stored = static fn (string $read): array => [
            (array) DB::table('hardware')->where('public_id', basename($read))->first(),
            DB::table('integration_keys')->whereNotNull('revoked_at')->count(),
        ];
        $write = fn (string $method, string $tail, ?array $body = null): \Closure => fn (string $read, array $headers): TestResponse => $this->callOperation($method, $read.$tail, $body, $headers);
        $each = static fn (\Closure $record, \Closure $send): array => ['record' => $record, 'write' => $send, 'meanwhile' => $rename, 'stored' => $stored];

        return [
            'changeHardware' => $each($reader, $write('PATCH', '', ['name' => 'Changed reader'])),
            'retireHardware' => $each($reader, $write('DELETE', '')),
            'revokeHardwareKey' => $each($setUp, $write('DELETE', '/key')),
            'setHardwareLocation' => $each($reader, $write('PUT', '/location', ['type' => 'tool', 'id' => $toolId])),
            'clearHardwareLocation' => $each($located, $write('DELETE', '/location')),
            'setHardwareCredentialTypes' => $each($reader, $write('PUT', '/credentialTypes', ['credentialTypes' => ['badge']])),
            'setHardwareScreen' => $each($reader, $write('PUT', '/screen', ['layout' => 'welcome', 'values' => ['heading' => 'Welcome']])),
            'setHardwareDemonstration' => $each($reader, $write('PUT', '/demonstration', ['name' => 'frontDoor'])),
            'clearHardwareDemonstration' => $each($reader, $write('DELETE', '/demonstration')),
        ];
    }

    /**
     * Add a reader through the operation, not set up yet.
     *
     * @param  array<string, string>  $as  Who adds it.
     * @return TestResponse<Response> The answer: the reader and its set-up code.
     */
    private function added(array $as): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader '.bin2hex(random_bytes(4)), 'type' => 'reader'], $as)->assertStatus(201);
    }
}
