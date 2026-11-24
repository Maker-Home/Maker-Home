<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\Certifications\CertificationHolding;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The permissions a holding carries, in short words (docs/design.md PRM-1, PRM-3, PRM-8, SEC-10):
 * the same permissions as its keys, in the catalogue's order, each with its summary, the permission's short
 * words for a member, given to a caller who may see the holder's roles, the holder among them, and to
 * nobody else, a guardian and an adult of the holder's household included. The clock is stopped at the start of each test.
 */
final class CarriedPermissionWordsTest extends RoleNeedsTestCase
{
    public function test_the_holder_and_a_caller_who_sees_their_roles_read_the_words_and_a_guardian_a_relative_and_one_who_may_not_see_roles_read_none(): void
    {
        ['payer' => $guardian, 'adult' => $relative, 'minor' => $holder] = $this->people->household();
        $holding = $this->grantTo($holder, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationView, Permission::CertificationsCertificationHoldingView]));
        [$admin, $adminAs] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $seeing = [
            'the holder' => $this->callers->signedIn($holder)['headers'],
            'the holder\'s personal token' => $this->callers->withPersonalToken($holder)['headers'],
            'a system admin' => $adminAs,
            'a system admin\'s personal token' => $this->callers->withPersonalToken($admin)['headers'],
            'an integration key that sees roles' => KeysAlone::headers($this->key([Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::CertificationsCertificationHoldingView])),
        ];
        foreach ($seeing as $who => $as) {
            $answer = $this->holdingOf($holding, $as);
            $carries = (array) $answer['carries'];
            $this->assertContains(Permission::MembersPersonList->value, $carries, $who);
            $this->assertSame($carries, array_column((array) $answer['carriedPermissions'], 'permission'), "{$who}: the same permissions as its keys, in the catalogue's order.");
            foreach ((array) $answer['carriedPermissions'] as $carried) {
                $this->assertSame(Permission::from((string) $carried['permission'])->summary(), $carried['summary'], "{$who}: each summary is the permission's short words.");
            }
        }
        $given = $this->holdingOf($holding, $adminAs)['carriedPermissions'];
        $this->assertContains(['permission' => Permission::MembersPersonList->value, 'summary' => 'List and search people'], $given);
        $this->assertContains(['permission' => Permission::MembersPersonView->value, 'summary' => "View a person's record"], $given);
        $this->assertContains(['permission' => Permission::EventsEventRegistrationView, Permission::EventsEventRegistrationMineView->value, 'summary' => "View people's registrations for events"], $given);
        $this->assertContains(['permission' => Permission::CertificationsCertificationHoldingView, Permission::CertificationsCertificationHoldingMineView->value, 'summary' => 'See who holds a certification'], $given);

        [, $holdingsOnly] = $this->signedIn([Permission::CertificationsCertificationHoldingView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        foreach (['an adult of the holder\'s household' => $this->callers->signedIn($relative)['headers'], 'an admin who may not see roles' => $holdingsOnly] as $who => $as) {
            $response = $this->read($holding, $as);
            $this->assertSame(200, $response->getStatusCode(), $who);
            $answer = (array) $response->json();
            $this->assertArrayNotHasKey('carriedPermissions', $answer, $who);
            $this->assertArrayNotHasKey('carries', $answer, $who);
        }
        $this->assertStringNotContainsString('carriedPermissions', (string) $this->read($holding, $this->callers->signedIn($guardian)['headers'])->getContent(), 'A guardian reads none.');
        // A field shown with a permission is given by that permission alone, as the answer writer gives every
        // such field: a token its holder narrowed to certifications is given the words exactly where it is
        // given the keys, which the holder's own sight of their roles gives them.
        $narrowed = $this->holdingOf($holding, $this->callers->withPersonalToken($holder, [TokenScope::CertificationsRead])['headers']);
        $this->assertSame(array_key_exists('carries', $narrowed), array_key_exists('carriedPermissions', $narrowed));
        $this->assertSame((array) ($narrowed['carries'] ?? []), array_column((array) ($narrowed['carriedPermissions'] ?? []), 'permission'));
        $this->read($holding, $this->callers->signedIn($this->people->person())['headers'])->assertStatus(404);
        $this->read($holding, [])->assertStatus(401);
    }

    /**
     * One holding as its read gives it to a caller.
     *
     * @param  CertificationHolding  $holding  The holding.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, mixed>
     */
    private function holdingOf(CertificationHolding $holding, array $as): array
    {
        return (array) $this->read($holding, $as)->assertStatus(200)->json();
    }

    /**
     * Read a holding, as a caller.
     *
     * @param  CertificationHolding  $holding  The holding.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function read(CertificationHolding $holding, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/certificationHoldings/'.$holding->public_id, headers: $as);
    }
}
