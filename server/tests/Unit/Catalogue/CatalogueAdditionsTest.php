<?php

declare(strict_types=1);

namespace Tests\Unit\Catalogue;

use App\Contracts\SettingsReader;
use App\Enums\ActorType;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\HookArea;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\CredentialType;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\RenewalHoldReason;
use App\Enums\Queues\QueueRecordType;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Enums\WorkingTable;
use App\Enums\WorkingTableWriter;
use App\Services\Contract\CatalogueBlock;
use App\Services\RateLimits\SourceLimiter;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Permissions\LevelPermissions;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use App\Support\PublicId;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\RateLimits\RateLimitTarget;
use App\Support\SettingDeclarations;
use Illuminate\Http\Request;
use Tests\Support\StaticSettings;
use Tests\TestCase;

/**
 * What every catalogue value holds, so that one a part adds is whole (docs/design.md API-10, PRM-2,
 * PRM-14, R190): each has a meaning, each permission sits at a level or stands apart and is reachable, the
 * two marks reach the contract, each scope of a link or a hand-over carries nothing of its person's, each
 * queue starts with a starting role, and the two classes now counted by target are counted so.
 */
final class CatalogueAdditionsTest extends TestCase
{
    public function test_every_value_of_every_catalogue_that_carries_meanings_has_one(): void
    {
        $block = $this->app->make(CatalogueBlock::class)->block();
        foreach (['relationships', 'permissions', 'rateLimitClasses', 'reauthentication', 'scopes', 'visibilityClasses', 'queues', 'refusalCodes'] as $name) {
            $catalogue = $block[$name];
            $this->assertIsArray($catalogue);
            foreach ($catalogue as $value => $entry) {
                $this->assertIsArray($entry);
                $meaning = $entry['meaning'] ?? $entry['item'] ?? '';
                $this->assertIsString($meaning);
                $this->assertNotSame('', trim($meaning), "{$name}.{$value}");
            }
        }
    }

    public function test_every_case_of_the_types_the_contract_does_not_carry_says_what_it_is(): void
    {
        $enums = [HoldingLimitType::class, CredentialType::class, ActorType::class, QueueRecordType::class, InvoiceLineType::class, RenewalHoldReason::class, SinglePurposeLinkType::class, SinglePurposeLinkSubject::class];
        foreach ($enums as $enum) {
            foreach ((new \ReflectionEnum($enum))->getCases() as $case) {
                $this->assertNotFalse($case->getDocComment(), $enum.'::'.$case->getName());
            }
        }
        $hooks = HookName::cases();
        foreach (array_slice($hooks, (int) array_search(HookName::WebhookSubscriptionChanged, $hooks, true) + 1) as $hook) {
            $this->assertNotFalse((new \ReflectionEnumBackedCase(HookName::class, $hook->name))->getDocComment(), $hook->value);
        }
        $areas = HookArea::cases();
        foreach (array_slice($areas, (int) array_search(HookArea::SignInAndSecurity, $areas, true) + 1) as $area) {
            $this->assertNotFalse((new \ReflectionEnumBackedCase(HookArea::class, $area->name))->getDocComment(), $area->value);
        }
        foreach (WorkingTable::cases() as $table) {
            $this->assertStringEndsWith('.', $table->reason(), $table->value);
        }
    }

    public function test_every_permission_sits_at_a_level_or_stands_apart_and_one_at_none_is_reached_another_way(): void
    {
        foreach (Permission::cases() as $permission) {
            $this->assertTrue($permission->level() !== null || LevelPermissions::standsApart($permission), $permission->value);
            if ($permission->level() === Level::None) {
                $this->assertTrue($permission->relationships() !== [] || $permission->heldInGoodStanding(), "{$permission->value} is at none, so a relationship or good standing gives it.");
            }
        }
        $this->assertSame(Level::Edit, Permission::MoneyInvoicePay->level(), 'An admin who raises an invoice can charge it.');
        $this->assertSame([Relationship::Own, Relationship::ScopeSubject], Permission::MoneyInvoicePay->relationships(), 'A household\'s payer never charges another person\'s invoice to their saved method.');
    }

    public function test_charging_a_saved_method_is_held_by_the_system_admin_and_the_roles_at_money_edit_and_never_by_the_employee_role(): void
    {
        $holders = [];
        foreach (StartingRoles::all() as $role) {
            if (in_array(Permission::MoneyInvoicePay, $role->gives(), true)) {
                $holders[] = $role->name;
            }
        }

        $this->assertSame(['System admin', 'Membership', 'Treasurer', 'Events'], $holders, 'The system admin has all permissions.');
        $this->assertNotContains('Employee', $holders, 'The employee role changes a membership and orders no charge on a member\'s method.');
        $this->assertTrue(Permission::MoneyInvoicePay->personOnly(), 'An integration key is never given it.');
    }

    public function test_holding_the_work_of_a_recovery_case_does_not_let_a_key_charge_a_saved_method(): void
    {
        $workers = [];
        foreach (StartingRoles::all() as $role) {
            if (in_array(Permission::MoneyRecoveryWork, $role->gives(), true)) {
                $workers[] = $role->name;
                $this->assertContains(Permission::MoneyInvoicePay, $role->gives(), "{$role->name} works a case, so it can retry the charge under the permission that charges.");
            }
        }

        $this->assertSame(['System admin', 'Membership', 'Treasurer', 'Events'], $workers, 'The system admin has all permissions.');
        $this->assertFalse(Permission::MoneyRecoveryWork->personOnly(), 'A key may note a case and extend its grace.');
        $this->assertTrue(Permission::MoneyInvoicePay->personOnly(), 'The retry asks the permission that charges, which no key may hold.');
    }

    public function test_running_a_report_and_the_accounting_export_read_personal_data_and_a_refund_is_for_a_person_at_manage(): void
    {
        $this->assertTrue(Permission::ReportsReportRun->readsPersonalData());
        $this->assertTrue(Permission::MoneyAccountingExport->readsPersonalData());
        $this->assertSame(Level::Manage, Permission::MoneyPaymentRefund->level());
        $this->assertTrue(Permission::MoneyPaymentRefund->personOnly());
        $this->assertSame(Level::Edit, Permission::MoneyHeldPaymentAssign->level(), 'Giving a held payment to its member stays at edit; refunding it is asked under the refund.');
    }

    public function test_the_two_new_marks_reach_the_contracts_catalogue_and_good_standing_is_for_a_person_only(): void
    {
        $catalogue = $this->app->make(CatalogueBlock::class);
        /** @var array<string, array<string, mixed>> $permissions */
        $permissions = $catalogue->block()['permissions'];

        foreach (Permission::cases() as $permission) {
            $entry = $permissions[$permission->value];
            $this->assertSame($permission->heldInGoodStanding(), $entry['heldInGoodStanding'] ?? false, $permission->value);
            $this->assertSame(array_map(static fn (HoldingLimitType $type): string => $type->value, $permission->mayBeLimitedTo()), $entry['mayBeLimitedTo'] ?? [], $permission->value);
            if ($permission->heldInGoodStanding() && $permission->readsPersonalData()) {
                $this->assertTrue($permission->personOnly(), "{$permission->value} reads people's data and cannot be harvested by a key.");
            }
        }
        $this->assertTrue($permissions[Permission::MembersDirectorySearch->value]['heldInGoodStanding'] ?? false);
        $this->assertSame(['mailingList'], $permissions[Permission::MessagesBlastSend->value]['mayBeLimitedTo'] ?? null);
    }

    public function test_money_is_seen_by_its_payer_and_the_adults_of_the_account_and_never_by_a_child(): void
    {
        $this->assertSame([Relationship::Own, Relationship::Payer, Relationship::HouseholdAdult], VisibilityClass::Money->seenThrough());
        $this->assertNotContains(Relationship::HouseholdUnder18, VisibilityClass::Money->seenThrough());
        $this->assertNotContains(Relationship::Child, VisibilityClass::Money->seenThrough());
        $this->assertSame(Permission::MoneyAccountView, VisibilityClass::Money->seenWith());
    }

    public function test_the_scope_of_a_link_or_a_hand_over_carries_no_roles_reaches_nobody_else_and_gives_no_reauthentication(): void
    {
        $narrow = [TokenScope::PayLink, TokenScope::ConfirmSubscriptionLink, TokenScope::SubscriptionsLink, TokenScope::StopDonationLink, TokenScope::ManageRegistrationLink, TokenScope::ConfirmRegistrationAddressLink, TokenScope::WaitlistEntryLink, TokenScope::MembershipInvitationLink, TokenScope::SignatureRequestLink, TokenScope::NoShowAppealLink, TokenScope::HandOver];
        foreach ($narrow as $scope) {
            $this->assertFalse($scope->carriesRoles(), $scope->value);
            $this->assertFalse($scope->reachesOthers(), $scope->value);
            $this->assertFalse($scope->canReauthenticate(), $scope->value);
        }
        $scopes = array_map(static fn (SinglePurposeLinkType $type): TokenScope => $type->scope(), SinglePurposeLinkType::cases());
        $this->assertSame($scopes, array_values(array_unique($scopes, SORT_REGULAR)), 'Each type of link has a scope of its own.');
        foreach ($scopes as $scope) {
            $this->assertContains($scope, $narrow);
            $this->assertNotSame(TokenScope::HandOver, $scope, 'A hand-over is no link.');
        }
        $this->assertSame(SinglePurposeLinkSubject::RecoveryCase, SinglePurposeLinkType::PayOverdue->subject());
    }

    public function test_each_queue_starts_with_a_starting_role_found_by_its_key_and_tells_the_name_of_its_person(): void
    {
        $names = array_map(static fn (RoleDefinition $definition): string => $definition->name, StartingRoles::all());
        foreach (QueueKey::cases() as $queue) {
            $this->assertContains($queue->startingRole(), $names, $queue->value);
            $this->assertNotNull(StartingRoles::keyOf($queue->startingRole()), $queue->value);
            $tells = $queue->tells();
            $this->assertTrue($tells === [] || $tells[0] === VisibilityClass::Name, $queue->value);
        }
        $this->assertSame([VisibilityClass::Name, VisibilityClass::Money], QueueKey::Disputes->tells());
        $this->assertSame('Treasurer', QueueKey::Disputes->startingRole());
    }

    public function test_every_working_table_but_the_frameworks_own_is_written_through_the_store(): void
    {
        $framework = ['migrations', 'jobs', 'failed_jobs', 'cache', 'cache_locks', 'sessions', 'oauth_access_tokens', 'oauth_refresh_tokens', 'oauth_auth_codes'];
        foreach (WorkingTable::cases() as $table) {
            $writer = in_array($table->value, $framework, true) ? WorkingTableWriter::Framework : WorkingTableWriter::Store;
            $this->assertSame($writer, $table->writer(), $table->value);
        }
    }

    public function test_a_signed_in_member_and_an_admin_are_also_counted_by_the_target_a_call_names(): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $settings);
        $person = PublicId::fromBits(str_repeat(chr(7), 16));
        $caller = new Caller(CredentialType::Token, $person, PublicId::fromBits(str_repeat(chr(8), 16)), [TokenScope::Everything]);

        foreach ([RateLimitClass::SignedInMember, RateLimitClass::Admin] as $class) {
            $this->assertContains(CountedBy::Target, $class->countedBy(), $class->value);
            $request = Request::create('/api/v1/anything');
            (new AddressFacts('203.0.113.9'))->keepOn($request);
            $caller->keepOn($request);
            (new RateLimitTarget('sampleTarget'))->keepOn($request);

            $counts = $this->app->make(SourceLimiter::class)->countsFor($class, $request);

            $this->assertSame([CountedBy::Person, $person->value], array_slice($counts[0], 0, 2), $class->value);
            $this->assertSame([CountedBy::Target, 'sampleTarget', $settings->integer(RateLimitSettings::perTarget($class))], $counts[1] ?? null, $class->value);
        }
        $this->assertSame(20, $settings->integer(RateLimitSettings::perTarget(RateLimitClass::SignedInMember)));
        $this->assertSame(60, $settings->integer(RateLimitSettings::perTarget(RateLimitClass::Admin)));
    }

    public function test_mail_to_an_address_a_member_typed_is_counted_by_its_own_number_and_not_the_classs(): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->app->instance(SettingsReader::class, new StaticSettings($values));
        $caller = new Caller(CredentialType::Token, PublicId::fromBits(str_repeat(chr(7), 16)), PublicId::fromBits(str_repeat(chr(8), 16)), [TokenScope::Everything]);

        $fingerprints = $this->app->make(AddressFingerprints::class);
        $subject = 'typedAddress:'.$fingerprints->of('someone@example.org');

        foreach ([RateLimitClass::SignedInMember, RateLimitClass::Admin] as $class) {
            $request = Request::create('/api/v1/anything');
            (new AddressFacts('203.0.113.9'))->keepOn($request);
            $caller->keepOn($request);
            RateLimitTarget::typedAddress(' Someone@Example.org ', $fingerprints)->keepOn($request);

            $counts = $this->app->make(SourceLimiter::class)->countsFor($class, $request);

            $this->assertSame([CountedBy::Target, $subject, 5, RateLimitSettings::TYPED_ADDRESS_PER_TARGET], $counts[1] ?? null, $class->value);
        }
    }

    public function test_a_typed_address_is_a_target_only_as_its_one_maker_makes_it(): void
    {
        $fingerprints = $this->app->make(AddressFingerprints::class);
        $this->assertSame(RateLimitTarget::typedAddress('someone@example.org', $fingerprints)->subject, RateLimitTarget::typedAddress("  SOMEONE@example.ORG\t", $fingerprints)->subject, 'Two spellings of one address are one target.');
        $this->assertStringNotContainsString('someone', RateLimitTarget::typedAddress('someone@example.org', $fingerprints)->subject, 'The address is not kept in the open.');
        $this->assertNull((new RateLimitTarget('sampleTarget'))->setting(), 'Any other target is counted by its class\'s number.');
        $this->assertSame('sampleSearchesPerMinute', (new RateLimitTarget('sampleTarget', 'sampleSearchesPerMinute'))->setting(), 'A target that names a setting of its own is counted by it.');
        $this->assertSame(RateLimitSettings::TYPED_ADDRESS_PER_TARGET, (new RateLimitTarget(RateLimitTarget::typedAddress('someone@example.org', $fingerprints)->subject, 'sampleSearchesPerMinute'))->setting(), 'A typed address is always counted by its own setting.');

        $this->expectException(\InvalidArgumentException::class);
        new RateLimitTarget('typedAddress:someone@example.org');
    }
}
