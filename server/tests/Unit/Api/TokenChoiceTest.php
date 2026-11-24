<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Support\Api\Caller;
use App\Support\Api\TokenChoice;
use App\Support\PublicId;
use PHPUnit\Framework\TestCase;

/**
 * The one test of what a personal token its person narrowed reaches (docs/design.md API-18, API-24): an
 * entry for reading or changing an area, changing including reading, the admin work beside it where only a
 * role gives the permission; every credential that is not a narrowed token held to the scopes declared.
 */
final class TokenChoiceTest extends TestCase
{
    public function test_a_narrowed_token_reaches_its_areas_reading_with_either_entry_and_changing_with_the_changing_one_alone(): void
    {
        $read = self::token([TokenScope::EventsRead]);
        $change = self::token([TokenScope::EventsChange]);

        $this->assertTrue(TokenChoice::admits($read, Permission::EventsEventRegistrationView, Permission::EventsEventRegistrationMineView, false));
        $this->assertFalse(TokenChoice::admits($read, Permission::EventsRegistrationRegister, true));
        $this->assertTrue(TokenChoice::admits($change, Permission::EventsEventRegistrationView, Permission::EventsEventRegistrationMineView, false), 'Changing includes reading.');
        $this->assertTrue(TokenChoice::admits($change, Permission::EventsRegistrationRegister, true));
        $this->assertFalse(TokenChoice::admits($change, Permission::MoneyInvoicePay, true));
        $this->assertFalse(TokenChoice::admits($change, Permission::MembersPersonView, false), 'Another area is not given.');
    }

    public function test_a_permission_only_a_role_gives_asks_the_admin_work_beside_its_area_and_the_refusal_says_which_is_missing(): void
    {
        $area = TokenChoice::refusal(self::token([TokenScope::MembersRead]), Permission::MembersDateOfBirthView, false);
        $none = TokenChoice::refusal(self::token([TokenScope::RolePowers]), Permission::MembersDateOfBirthView, false);

        $this->assertSame(RefusalCode::ScopeExcludes, $area?->code);
        $this->assertSame('This token was not given your admin work. Make a new token that includes it.', $area->message);
        $this->assertSame("The token's scopes do not include rolePowers, which this operation needs beside membersRead (API-24).", $area->devMessage);
        $this->assertSame('This token was not given Members: read. Make a new token that includes it.', $none?->message);
        $this->assertNull(TokenChoice::refusal(self::token([TokenScope::MembersRead, TokenScope::RolePowers]), Permission::MembersDateOfBirthView, false));
        $this->assertNull(TokenChoice::refusal(self::token([TokenScope::MembersRead]), Permission::MembersPersonView, false), 'A relationship gives it, so no role is asked.');
        $this->assertTrue(TokenChoice::needsRolePowers(Permission::MembersDateOfBirthView));
        $this->assertTrue(TokenChoice::needsRolePowers(Permission::SystemQueueWork), 'Only a role held gives queueRole.');
        $this->assertFalse(TokenChoice::needsRolePowers(Permission::MembersWebsiteDirectoryView), 'Good standing is the person\'s.');
        $this->assertFalse(TokenChoice::needsRolePowers(Permission::EventsRegistrationRegister));
    }

    public function test_a_caller_that_is_not_a_narrowed_token_is_held_to_the_scopes_declared_alone(): void
    {
        $everything = self::token([TokenScope::Everything]);
        $link = new Caller(CredentialType::Link, self::id('PersonId00000000000001'), self::id('SessionId0000000000001'), [TokenScope::StopDonationLink]);
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: self::id('KeyId00000000000000001'));

        $this->assertTrue(TokenChoice::admits($everything, Permission::MoneyInvoicePay, true));
        $this->assertNull(TokenChoice::refusal($everything, Permission::MoneyInvoicePay, true));
        $this->assertTrue(TokenChoice::admits($key, Permission::MoneyInvoicePay, true), 'A key alone consults no scope.');
        $this->assertTrue(TokenChoice::admits(Caller::nobody(), Permission::MoneyInvoicePay, true));
        $this->assertFalse(TokenChoice::admits($link, Permission::MembersRecurringItemTake, true));
        $this->assertTrue(TokenChoice::admits($link, Permission::MembersRecurringItemTake, true, TokenScope::Everything, TokenScope::StopDonationLink));
        $this->assertFalse(TokenChoice::admits(self::token([TokenScope::MembersChange]), Permission::MembersRecurringItemTake, true, TokenScope::StopDonationLink), 'A choice reaches only what takes everything.');
        $this->assertFalse(TokenChoice::isNarrowed($everything));
        $this->assertFalse(TokenChoice::isNarrowed(self::token([TokenScope::Everything, TokenScope::MembersRead])), 'A token that carries everything is not narrowed.');
        $this->assertFalse(TokenChoice::isNarrowed($key));
    }

    public function test_a_choice_is_kept_once_in_the_catalogues_order_with_a_reading_entry_left_out_beside_its_changing_one(): void
    {
        $this->assertSame(
            [TokenScope::MembersChange, TokenScope::EventsRead, TokenScope::RolePowers],
            TokenChoice::kept([TokenScope::RolePowers, TokenScope::EventsRead, TokenScope::MembersRead, TokenScope::MembersChange, TokenScope::EventsRead]),
        );
        $this->assertSame([TokenScope::MoneyRead], TokenChoice::kept([TokenScope::MoneyRead]));
    }

    public function test_every_area_has_an_entry_for_reading_and_one_for_changing_and_each_is_named_as_a_refusal_names_it(): void
    {
        foreach (Area::cases() as $area) {
            $read = TokenScope::entry($area, false);
            $change = TokenScope::entry($area, true);
            $this->assertSame([$area, false, $area, true], [$read->area(), $read->changes(), $change->area(), $change->changes()]);
            $this->assertTrue($read->isChoice() && $change->isChoice());
            $this->assertSame([$read, $change], TokenChoice::entriesIncluding(self::permissionOf($area), false));
            $this->assertSame([$change], TokenChoice::entriesIncluding(self::permissionOf($area), true));
        }
        $this->assertSame('Money: read and change', TokenChoice::name(TokenScope::MoneyChange));
        $this->assertSame('Certifications: read', TokenChoice::name(TokenScope::CertificationsRead));
        $this->assertSame('your admin work', TokenChoice::name(TokenScope::RolePowers));
        $this->assertNull(TokenScope::RolePowers->area());
        $this->assertTrue(TokenScope::RolePowers->carriesRoles());
        $this->assertFalse(TokenScope::MembersChange->carriesRoles(), 'An area\'s entry carries none of the person\'s roles.');
    }

    /**
     * A personal token's caller with these scopes.
     *
     * @param  list<TokenScope>  $scopes  Its scopes.
     */
    private static function token(array $scopes): Caller
    {
        return new Caller(CredentialType::PersonalToken, self::id('PersonId00000000000001'), self::id('SessionId0000000000001'), $scopes);
    }

    /**
     * A public id from its text.
     *
     * @param  string  $text  The id's text.
     *
     * @throws \LogicException When the text is not a public id.
     */
    private static function id(string $text): PublicId
    {
        $id = PublicId::fromText($text);

        return $id instanceof PublicId ? $id : throw new \LogicException('Not a public id: '.$text);
    }

    /**
     * Some permission of an area.
     *
     * @param  Area  $area  The area.
     *
     * @throws \LogicException When the catalogue has none, which it never does.
     */
    private static function permissionOf(Area $area): Permission
    {
        foreach (Permission::cases() as $permission) {
            if ($permission->area() === $area) {
                return $permission;
            }
        }

        throw new \LogicException('Every area has a permission.');
    }
}
