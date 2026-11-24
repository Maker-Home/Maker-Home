<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Areas\ChangeAreaRequest;
use App\Http\Requests\Areas\CreateAreaRequest;
use App\Http\Requests\Areas\RetireAreaRequest;
use App\Http\Requests\Areas\SetAreaRequirementsRequest;
use App\Http\Requests\Certifications\CreateCertificationRequest;
use App\Http\Requests\Places\OutOfServiceMarkRequest;
use App\Http\Requests\Tools\ChangeToolRequest;
use App\Http\Requests\Tools\CreateToolRequest;
use App\Http\Requests\Tools\SetToolRequirementsRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\IntegrationKeys\KeyActsTestCase;

/**
 * The writes of tools and areas take the place's tag (docs/design.md API-26, ACC-29, ACC-12, CERT-2), the
 * clock stopped: changing one, retiring it, taking it out of service, returning it to service and setting what
 * it requires are each refused without the tag, and from a tag another admin's change moved past, with
 * nothing written and no audit entry, and taken from the current one, answering the place with its new tag. A
 * weak tag and `*` are refused as malformed, and a personal token and an integration key are held to it as a
 * person is.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class PlaceTagsTest extends KeyActsTestCase
{
    use GuardedWrites;

    /** What an admin who reads and keeps tools and areas holds. */
    private const array KEEPER = [
        Permission::AccessToolView, Permission::AccessToolCreate, Permission::AccessToolDelete, Permission::AccessToolEdit, Permission::AccessAreaView, Permission::AccessAreaCreate, Permission::AccessAreaDelete, Permission::AccessAreaEdit,
        Permission::AccessAreaReturnToService, Permission::AccessAreaTakeOutOfService, Permission::AccessToolReturnToService, Permission::AccessToolTakeOutOfService, Permission::CertificationsCertificationView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate,
    ];

    /** @var ?array<string, string> The headers of the admin who makes the places and changes them meanwhile. */
    private ?array $other = null;

    /**
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [
            CreateToolRequest::class, ChangeToolRequest::class, SetToolRequirementsRequest::class, CreateAreaRequest::class, ChangeAreaRequest::class,
            RetireAreaRequest::class, SetAreaRequirementsRequest::class, OutOfServiceMarkRequest::class, CreateCertificationRequest::class,
        ];
    }

    public function test_each_write_of_a_tool_or_an_area_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->signedIn(self::KEEPER);

        $this->assertRefusedWithoutTag($this->writes(), $as);
        $this->assertStaleRefusedAndCurrentTaken($this->writes(), $as);
    }

    public function test_a_weak_tag_and_any_tag_are_refused_as_malformed(): void
    {
        [, $as] = $this->signedIn(self::KEEPER);

        $this->assertWeakAndAnyRefused($this->writes()['changeTool'], $as);
        $this->assertWeakAndAnyRefused($this->writes()['changeArea'], $as);
    }

    public function test_a_personal_token_and_an_integration_key_are_held_to_the_tag_as_a_person_is(): void
    {
        [, $token] = $this->withPersonalToken(self::KEEPER);
        $key = ['MH-Integration-Key' => $this->key(self::KEEPER)->text->text()];

        $this->assertGuardedFor($this->writes()['takeToolOutOfService'], $token, 'A personal token');
        $this->assertGuardedFor($this->writes()['setAreaRequirements'], $key, 'An integration key');
    }

    /**
     * Each guarded write of a tool or an area, on a place of its own.
     *
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed}>
     */
    private function writes(): array
    {
        $other = $this->other ??= $this->signedIn(self::KEEPER)[1];
        $tool = fn (): string => '/api/v1/tools/'.$this->made('/api/v1/tools', $other);
        $area = fn (): string => '/api/v1/areas/'.$this->made('/api/v1/areas', $other);
        $marked = function (\Closure $place) use ($other): string {
            $read = $place();
            $this->callOperationFromRead('PUT', $read.'/outOfServiceMark', ['reason' => 'Belt off'], $other)->assertStatus(200);

            return $read;
        };
        $rename = function (string $read) use ($other): void {
            $this->callOperationFromRead('PATCH', $read, ['name' => 'Renamed '.bin2hex(random_bytes(3))], $other)->assertStatus(200);
        };
        $stored = static fn (string $read): array => [
            (array) DB::table(str_contains($read, '/tools/') ? 'tools' : 'areas')->where('public_id', basename($read))->first(),
            DB::table('tool_certifications')->count(),
            DB::table('area_certifications')->count(),
        ];
        $certificationId = (string) $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Certification '.bin2hex(random_bytes(4))], $other)->assertStatus(201)->json('id');
        $write = fn (string $method, string $tail, ?array $body = null): \Closure => fn (string $read, array $headers): TestResponse => $this->callOperation($method, $read.$tail, $body, $headers);
        $each = static fn (\Closure $record, \Closure $send): array => ['record' => $record, 'write' => $send, 'meanwhile' => $rename, 'stored' => $stored];

        return [
            'changeTool' => $each($tool, $write('PATCH', '', ['name' => 'Changed tool'])),
            'retireTool' => $each($tool, $write('DELETE', '')),
            'takeToolOutOfService' => $each($tool, $write('PUT', '/outOfServiceMark', ['reason' => 'Blade dull'])),
            'returnToolToService' => $each(fn (): string => $marked($tool), $write('DELETE', '/outOfServiceMark')),
            'setToolRequirements' => $each($tool, fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read.'/requirements', ['certificationIds' => [$certificationId]], $headers)),
            'changeArea' => $each($area, $write('PATCH', '', ['name' => 'Changed area'])),
            'retireArea' => $each($area, $write('DELETE', '')),
            'takeAreaOutOfService' => $each($area, $write('PUT', '/outOfServiceMark', ['reason' => 'Flooded'])),
            'returnAreaToService' => $each(fn (): string => $marked($area), $write('DELETE', '/outOfServiceMark')),
            'setAreaRequirements' => $each($area, fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read.'/requirements', ['certifications' => [['certificationId' => $certificationId, 'required' => true]]], $headers)),
        ];
    }

    /**
     * Make a tool or an area through its operation.
     *
     * @param  string  $list  The path of its list, which makes one.
     * @param  array<string, string>  $as  Who makes it.
     * @return string Its id.
     */
    private function made(string $list, array $as): string
    {
        return (string) $this->callOperation('POST', $list, ['name' => 'Place '.bin2hex(random_bytes(4))], $as)->assertStatus(201)->json('id');
    }
}
