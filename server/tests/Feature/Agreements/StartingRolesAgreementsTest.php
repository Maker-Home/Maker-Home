<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\SignIn\SignInFactor;
use App\Models\Documents\Document;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\StartingRoles;
use Illuminate\Support\Facades\DB;

/**
 * What the starting roles do with an agreement (docs/design.md CNT-7, AGR-1, AGR-7, PRM-3): a holder of
 * Board member, which holds the messages area at manage, makes an agreement as a document, turns its signing
 * on, publishes a version and retires one; a holder of Membership is refused making one, as anyone without the
 * permission to manage documents is, and still records a signature on paper. The migration raises the board's
 * messages level where it is still the edit it was made with, and leaves one an admin changed as they set it.
 */
final class StartingRolesAgreementsTest extends AgreementsTestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'migrations/2026_11_19_677101_give_the_board_the_messages_area_at_manage.php';

    public function test_a_board_member_makes_publishes_and_retires_an_agreement_and_membership_records_a_signature_but_makes_none(): void
    {
        $board = $this->holding(StartingRoles::BOARD);
        $made = $this->callOperation('POST', '/api/v1/documents', ['title' => 'Shop release', 'body' => 'I take part at my own risk.', 'audience' => null], [...$board, 'Idempotency-Key' => 'document-'.$this->unknownId()->value])->assertStatus(201);
        $path = '/api/v1/documents/'.$made->json('id');
        $this->callOperation('PUT', $path.'/signing', ['holdsMemberships' => false, 'signatureLifetimeDays' => null], $this->withTagOf($path, $board))->assertStatus(200)->assertJsonPath('signing.signatureLifetimeDays', null);
        $this->callOperation('POST', $path.'/versions', ['title' => 'Shop release', 'body' => 'I take part at my own risk, and follow the rules.'], [...$this->withTagOf($path, $board), 'Idempotency-Key' => 'version-'.$this->unknownId()->value])->assertStatus(201)->assertJsonPath('version', 2);
        $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $board))->assertStatus(200);
        $this->assertNotNull($this->stored(Document::class)->where('public_id', $made->json('id'))->value('retired_at'));

        $membership = $this->holding(StartingRoles::MEMBERSHIP);
        $this->callOperation('POST', '/api/v1/documents', ['title' => 'Another agreement', 'body' => 'No.', 'audience' => null], [...$membership, 'Idempotency-Key' => 'document-'.$this->unknownId()->value])
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $agreement = $this->agreement(holdsMemberships: false);
        $person = $this->people->person();
        $today = $this->app->make(MembershipDays::class)->today();
        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/paperSignatures', ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'signedOn' => $today, 'nameAsSigned' => 'Paper Signer'], [...$membership, 'Idempotency-Key' => 'paper-'.$this->unknownId()->value])
            ->assertStatus(201);
        $this->assertTrue($this->signatures->isCurrent($person, $agreement, $this->app->make(MembershipDays::class)->now()));
    }

    public function test_the_migration_raises_the_boards_messages_level_made_at_edit_and_leaves_one_an_admin_changed(): void
    {
        $role = $this->starting(StartingRoles::BOARD);
        $asMade = $role->levels();
        try {
            $this->setMessages($role, Level::Edit);
            $last = (int) DB::table('audit_entries')->max('id');
            (require database_path(self::MIGRATION))->up();
            $this->assertSame(Level::Manage, $this->starting(StartingRoles::BOARD)->levels()->of(Area::Messages));
            $this->assertNotEmpty(DB::table('audit_entries')->where('id', '>', $last)->where('cause', 'install:startingRoles')->get(), 'The change is on the audit path, as the system\'s doing.');

            $this->setMessages($role, Level::View);
            (require database_path(self::MIGRATION))->up();
            $this->assertSame(Level::View, $this->starting(StartingRoles::BOARD)->levels()->of(Area::Messages), 'A level an admin set is left as they set it.');
        } finally {
            $this->app->make(RoleService::class)->change($this->starting(StartingRoles::BOARD), null, $asMade, null, ActedBy::system());
        }
    }

    /**
     * The headers of a new person signed in who holds a starting role, with a second factor just proven.
     *
     * @param  string  $name  The starting role's name.
     * @return array<string, string>
     */
    private function holding(string $name): array
    {
        $made = $this->callers->signedIn();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($made['person'], $this->starting($name), null, ActedBy::system()));
        $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }

    /**
     * A starting role, by its starting key.
     *
     * @param  string  $name  Its starting name.
     */
    private function starting(string $name): Role
    {
        $role = $this->app->make(RoleHoldings::class)->inUse()->where('starting_key', StartingRoles::keyOf($name))->orderBy('id')->first();
        $this->assertInstanceOf(Role::class, $role);

        return $role;
    }

    /**
     * Set a role's messages level, as an admin would.
     *
     * @param  Role  $role  The role.
     * @param  Level  $level  The level.
     */
    private function setMessages(Role $role, Level $level): void
    {
        $levels = $this->starting(StartingRoles::BOARD)->levels();
        $this->assertInstanceOf(Role::class, $this->app->make(RoleService::class)->change($role, null, new AreaLevels([...$levels->all(), Area::Messages->value => $level]), null, ActedBy::system()));
    }
}
