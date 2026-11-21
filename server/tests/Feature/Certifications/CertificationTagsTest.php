<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Certifications\ChangeCertificationRequest;
use App\Http\Requests\Certifications\CreateCertificationRequest;
use App\Http\Requests\Certifications\GrantCertificationRequest;
use App\Http\Requests\Certifications\RevokeCertificationHoldingRequest;
use App\Http\Requests\Certifications\SetCertificationPermissionsRequest;
use App\Http\Requests\Tools\CreateToolRequest;
use App\Http\Requests\Tools\SetToolRequirementsRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\IntegrationKeys\KeyActsTestCase;

/**
 * The writes of a certification and of a holding take the record's tag (docs/design.md API-26, CERT-1,
 * CERT-3, PRM-12), the clock stopped: changing a certification, deleting it, setting the permissions it
 * carries and revoking a holding are each refused without the tag, and from a tag another admin's change moved
 * past, with nothing written and no audit entry, and taken from the current one, answering the record with
 * its new tag. A weak tag and `*` are refused as malformed, and a personal token and an integration key are
 * held to it as a person is. What requires a certification, worked out from the tools that name it, leaves
 * its tag, and so does a change of the certification's period for a holding of it.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class CertificationTagsTest extends KeyActsTestCase
{
    use GuardedWrites;

    /** What the admin holds who keeps certifications, grants and revokes them and sets what they carry. */
    private const array KEEPER = [Permission::SystemGlobalAdmin];

    /** @var ?array<string, string> The headers of the admin who makes the records and changes them meanwhile. */
    private ?array $other = null;

    /**
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [
            CreateCertificationRequest::class, ChangeCertificationRequest::class, SetCertificationPermissionsRequest::class, GrantCertificationRequest::class,
            RevokeCertificationHoldingRequest::class, CreateToolRequest::class, SetToolRequirementsRequest::class,
        ];
    }

    public function test_each_write_of_a_certification_or_a_holding_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->signedIn(self::KEEPER);

        $this->assertRefusedWithoutTag($this->writes(), $as);
        $this->assertStaleRefusedAndCurrentTaken($this->writes(), $as);
    }

    public function test_a_weak_tag_and_any_tag_are_refused_as_malformed(): void
    {
        [, $as] = $this->signedIn(self::KEEPER);

        $this->assertWeakAndAnyRefused($this->writes()['changeCertification'], $as);
        $this->assertWeakAndAnyRefused($this->writes()['revokeCertificationHolding'], $as);
    }

    public function test_a_personal_token_and_an_integration_key_are_held_to_the_tag_as_a_person_is(): void
    {
        [, $token] = $this->withPersonalToken(self::KEEPER);
        $key = ['MH-Integration-Key' => $this->key(self::KEEPER)->text->text()];

        $this->assertGuardedFor($this->writes()['changeCertification'], $token, 'A personal token');
        $this->assertGuardedFor($this->writes()['revokeCertificationHolding'], $key, 'An integration key');
    }

    public function test_a_tool_that_comes_to_require_a_certification_leaves_its_tag(): void
    {
        [, $as] = $this->signedIn(self::KEEPER);
        $read = '/api/v1/certifications/'.$this->certification($as);
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200)->assertJsonPath('requiredBy.tools', []);
        $toolId = (string) $this->callOperation('POST', '/api/v1/tools', ['name' => 'Tool '.bin2hex(random_bytes(4))], $as)->assertStatus(201)->json('id');

        $this->callOperationFromRead('PUT', '/api/v1/tools/'.$toolId.'/requirements', ['certificationIds' => [basename($read)]], $as)->assertStatus(200);

        $after = $this->callOperation('GET', $read, headers: $as)->assertStatus(200)->assertJsonPath('requiredBy.tools.0.id', $toolId);
        $this->assertSame($before->json('etag'), $after->json('etag'), 'What requires it is worked out at each read.');
    }

    public function test_a_change_of_the_certifications_period_leaves_the_tag_of_a_holding_of_it(): void
    {
        [, $as] = $this->signedIn(self::KEEPER);
        $read = $this->holding($as);
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200)->assertJsonPath('validUntil', null);

        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$before->json('certification.id'), ['validityDays' => 30], $as)->assertStatus(200);

        $after = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);
        $this->assertNotNull($after->json('validUntil'));
        $this->assertNotNull($after->json('renewableFrom'));
        $this->assertSame($before->json('etag'), $after->json('etag'), 'Its days and its state are worked out at each read.');
    }

    /**
     * Each guarded write of a certification or a holding, on a record of its own.
     *
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed}>
     */
    private function writes(): array
    {
        $other = $this->other ??= $this->signedIn(self::KEEPER)[1];
        $certification = fn (): string => '/api/v1/certifications/'.$this->certification($other);
        $rename = function (string $read) use ($other): void {
            $this->callOperationFromRead('PATCH', $read, ['name' => 'Renamed '.bin2hex(random_bytes(3))], $other)->assertStatus(200);
        };
        $renameItsCertification = function (string $read) use ($other, $rename): void {
            $rename('/api/v1/certifications/'.$this->callOperation('GET', $read, headers: $other)->json('certification.id'));
        };
        $stored = static fn (string $read): array => [
            (array) DB::table(str_contains($read, '/certificationHoldings/') ? 'certification_holdings' : 'certifications')->where('public_id', basename($read))->first(),
            DB::table('certification_permissions_apart')->count(),
        ];
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $area === Area::Members ? 'view' : 'none';
        }

        return [
            'changeCertification' => ['record' => $certification, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PATCH', $read, ['description' => 'Changed.'], $headers), 'meanwhile' => $rename, 'stored' => $stored],
            'deleteCertification' => ['record' => $certification, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read, headers: $headers), 'meanwhile' => $rename, 'stored' => $stored],
            'setCertificationPermissions' => [
                'record' => $certification,
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read.'/permissions', ['levels' => $levels, 'permissionsApart' => [], 'within' => 'everywhere'], $headers),
                'meanwhile' => $rename,
                'stored' => $stored,
            ],
            'revokeCertificationHolding' => [
                'record' => fn (): string => $this->holding($other),
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read.'/revocation', ['reason' => 'Ran the saw without its guard.'], $headers),
                'meanwhile' => $renameItsCertification,
                'stored' => $stored,
            ],
        ];
    }

    /**
     * Define a certification through the operation.
     *
     * @param  array<string, string>  $as  Who defines it.
     * @return string Its id.
     */
    private function certification(array $as): string
    {
        return (string) $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Certification '.bin2hex(random_bytes(4))], $as)->assertStatus(201)->json('id');
    }

    /**
     * Grant a new certification to a new person through the operation.
     *
     * @param  array<string, string>  $as  Who grants it.
     * @return string The path of the holding's read.
     */
    private function holding(array $as): string
    {
        $person = $this->people->person();
        $granted = $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/certificationHoldings', ['certificationId' => $this->certification($as), 'note' => 'Showed the guard.'], $as)->assertStatus(200);

        return '/api/v1/certificationHoldings/'.$granted->json('id');
    }
}
