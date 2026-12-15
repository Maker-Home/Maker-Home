<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Programs\ChangeProgramRequest;
use App\Models\Certifications\Certification;
use App\Models\Programs\Program;
use App\Services\Certifications\Certifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a program grants, set by a manager of certifications limited to an area (docs/design.md CERT-1,
 * CERT-3, PRM-5): one newly named, and one dropped, asks the permission to manage that certification;
 * one the program grants already is kept when sent again and asks nothing more, so the program's form,
 * which sends every tick, works for a manager who sees a certification they may not manage. Only what
 * the change chose to clear is cleared.
 */
final class ProgramGrantsByStewardTest extends CertificationsTestCase
{
    public function test_a_steward_names_what_a_program_grants_inside_their_area_alone_and_keeps_one_they_see_but_may_not_manage(): void
    {
        $admin = $this->keeper();
        $shop = $this->area($admin['headers']);
        $elsewhere = $this->area($admin['headers']);
        $program = $this->program();
        $seen = $this->certification($admin['headers'], ['areaId' => $elsewhere, 'programId' => $program]);
        $outside = $this->certification($admin['headers'], ['areaId' => $elsewhere]);
        $ours = $this->certification($admin['headers'], ['areaId' => $shop]);
        $steward = $this->stewardOfPrograms($shop);

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program, ['grantedCertificationIds' => [$seen, $outside]], $steward)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['grantedCertificationIds']]]);
        $this->assertNull($this->programOf($outside), 'One outside the area is not given the program.');

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program, ['grantedCertificationIds' => [$seen, $ours]], $steward)->assertStatus(200)
            ->assertJsonPath('grantedCertifications.*.id', $this->sortedByName([$seen, $ours]));
        $this->assertSame($program, $this->programOf($ours));
        $this->assertSame($program, $this->programOf($seen), 'One the program grants already is kept, asking nothing more.');

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program, ['grantedCertificationIds' => []], $steward)->assertStatus(200);
        $this->assertNull($this->programOf($ours), 'One dropped that the steward manages is cleared.');
        $this->assertSame($program, $this->programOf($seen), 'One dropped that the steward may not manage stays.');
    }

    public function test_one_the_program_grants_already_and_moved_to_another_program_meanwhile_is_not_moved_back(): void
    {
        $admin = $this->keeper();
        $shop = $this->area($admin['headers']);
        $elsewhere = $this->area($admin['headers']);
        $program = $this->program();
        $other = $this->program();
        $seen = $this->certification($admin['headers'], ['areaId' => $elsewhere, 'programId' => $program]);
        $ours = $this->certification($admin['headers'], ['areaId' => $shop]);
        $steward = $this->stewardOfPrograms($shop);
        $seenKey = (int) $this->stored(Certification::class)->where('public_id', $seen)->value('id');
        $otherKey = (int) $this->stored(Program::class)->where('public_id', $other)->value('id');
        // Another admin moves the one the steward may not manage to another program after the steward's list
        // is read and before it is written.
        Events::listen('eloquent.saved: '.Program::class, static function () use ($seenKey, $otherKey): void {
            $moved = (new Certification)->newQuery()->whereKey($seenKey)->sole();
            if ($moved->program_id !== $otherKey) {
                $moved->program_id = $otherKey;
                $moved->save();
            }
        });

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program, ['name' => 'Renamed '.$this->ids->next()->value, 'grantedCertificationIds' => [$seen, $ours]], $steward)->assertStatus(200);

        $this->assertSame($program, $this->programOf($ours), 'One newly named is written.');
        $this->assertSame($other, $this->programOf($seen), 'One the steward may not manage is not moved back to the program.');
    }

    public function test_setting_what_a_program_grants_clears_only_what_it_was_told_to(): void
    {
        $admin = $this->keeper();
        $program = $this->program();
        $kept = $this->certification($admin['headers'], ['programId' => $program]);
        $cleared = $this->certification($admin['headers'], ['programId' => $program]);
        $programKey = (int) $this->stored(Program::class)->where('public_id', $program)->value('id');
        $clearedKey = (int) $this->stored(Certification::class)->where('public_id', $cleared)->value('id');

        DB::transaction(fn (): null => $this->app->make(Certifications::class)->setGrantedByProgram($programKey, [], [$clearedKey]));

        $this->assertNull($this->programOf($cleared));
        $this->assertSame($program, $this->programOf($kept), 'One the change did not choose to clear is not read again and cleared.');
    }

    /**
     * Call an operation, as the base class does, forgetting the program's change after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(ChangeProgramRequest::class);

        return $response;
    }

    /**
     * The headers of a steward: certifications at manage within one area, and a second role with no limit
     * that manages programs and sees every certification.
     *
     * @param  string  $areaId  The area.
     * @return array<string, string>
     */
    private function stewardOfPrograms(string $areaId): array
    {
        $steward = $this->limited(HoldingLimitType::Area, $areaId);
        $this->grantPermissions($steward['person'], [...self::everyPermissionOf([Area::Events]), Permission::CertificationsCertificationView, Permission::CertificationsCertificationHoldingView]);

        return $steward['headers'];
    }

    /**
     * The public id of the program that grants a certification now; null for none.
     *
     * @param  string  $certificationId  The certification's id.
     */
    private function programOf(string $certificationId): ?string
    {
        $key = $this->stored(Certification::class)->where('public_id', $certificationId)->value('program_id');

        return $key === null ? null : (string) $this->stored(Program::class)->whereKey($key)->value('public_id');
    }

    /**
     * Some certifications' ids in the order of their names, as a program answers them.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<string>
     */
    private function sortedByName(array $ids): array
    {
        return array_values(array_map(static fn (mixed $id): string => (string) $id, $this->stored(Certification::class)->whereIn('public_id', $ids)->orderBy('name')->orderBy('id')->pluck('public_id')->all()));
    }
}
