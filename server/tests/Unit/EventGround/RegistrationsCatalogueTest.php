<?php

declare(strict_types=1);

namespace Tests\Unit\EventGround;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookArea;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Support\Api\RefusalResponse;
use App\Support\Contract\ContractFrame;
use App\Support\EventGround\EventTermsSettings;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\LevelPermissions;
use App\Support\SettingDeclarations;
use Tests\TestCase;

/**
 * The values registering for an event adds to the catalogues (docs/design.md PRM-1, PRM-2, API-10, section
 * 6.3, EVT-3, EVT-7), each whole: where it sits, who is given it, the status it answers with and what it
 * means; with the charge origin, the type of invoice, the tag and the settings.
 */
final class RegistrationsCatalogueTest extends TestCase
{
    /** @var array<string, Level> Each key of registrations, with its level. */
    private const array KEYS = [
        'events.registration.register' => Level::None,
        'events.eventRegistration.view' => Level::View,
        'events.eventRegistration.cancel' => Level::Manage,
        'events.eventRegistration.reissuePass' => Level::Manage,
        'events.registration.viewAll' => Level::View,
        'events.registration.manage' => Level::Manage,
        'events.eventRegistration.mine.confirmAddress' => Level::None,
        'events.eventWaitlistEntry.view' => Level::View,
        'events.eventWaitlistEntry.delete' => Level::Manage,
        'events.waitlistPurchase.create' => Level::Manage,
    ];

    /** @var array<string, int> Each refusal code registrations add, with its status. */
    private const array REFUSALS = [
        'eventFull' => 409,
        'registrationClosed' => 409,
        'alreadyRegistered' => 409,
        'paymentUnderWay' => 409,
        'registrationNotHere' => 422,
        'passNotIssued' => 422,
        'ageLineExcludes' => 422,
    ];

    public function test_every_registrations_key_is_in_the_area_events_at_its_level_and_says_what_it_gives(): void
    {
        foreach (self::KEYS as $value => $level) {
            $permission = Permission::from($value);
            $this->assertSame(Area::Events, $permission->area(), $value);
            $this->assertSame($level, $permission->level(), $value);
            $this->assertFalse($permission->heldInGoodStanding(), $value);
            $this->assertNotFalse((new \ReflectionEnumBackedCase(Permission::class, $permission->name))->getDocComment(), $value);
        }
        $this->assertTrue(Permission::EventsRegistrationViewAll->readsPersonalData());
    }

    public function test_a_person_registers_reads_and_cancels_their_own_or_a_childs_an_adult_reads_the_family_accounts_no_role_registers_for_them_and_a_role_that_views_events_reads_everyones(): void
    {
        $this->assertSame([Relationship::Own, Relationship::Guardian], Permission::EventsRegistrationRegister->relationships());
        $this->assertSame([Relationship::Own, Relationship::Guardian, Relationship::ScopeSubject], Permission::EventsEventRegistrationCancel, Permission::EventsEventRegistrationMineCancel->relationships(), 'And the link that manages one registration.');
        $this->assertSame([Relationship::Own, Relationship::Payer, Relationship::HouseholdAdult, Relationship::Guardian, Relationship::ScopeSubject], Permission::EventsEventRegistrationView, Permission::EventsEventRegistrationMineView->relationships(), 'An adult on a family account reads the others\' registrations, and a person under 18 on it does not.');
        $this->assertSame([Relationship::ScopeSubject], Permission::EventsEventRegistrationMineConfirmAddress->relationships(), 'Only the link that proves an address presses its button.');
        $everything = LevelPermissions::givenBy(AreaLevels::everywhere(Level::Manage), []);
        $this->assertNotContains(Permission::EventsRegistrationRegister, $everything);
        $this->assertContains(Permission::EventsEventRegistrationView, Permission::EventsEventRegistrationMineView, LevelPermissions::givenBy(AreaLevels::everywhere(Level::View), []), 'A role that views events reads every person\'s registrations.');
        $this->assertContains(Permission::EventsEventRegistrationCancel, Permission::EventsEventRegistrationMineCancel, $everything, 'A role that manages events cancels every registration.');
        $this->assertSame([Relationship::Own, Relationship::Guardian], Permission::EventsEventRegistrationReissuePass, Permission::EventsEventRegistrationMineReissuePass->relationships(), 'A new pass is sent for one\'s own or a child\'s, and never by a link.');
        $this->assertContains(Permission::EventsEventRegistrationReissuePass, Permission::EventsEventRegistrationMineReissuePass, $everything, 'A role that manages events sends a new pass for any registration.');
        $this->assertContains(Permission::EventsRegistrationManage, $everything);
        $this->assertSame([], Permission::EventsRegistrationManage->relationships());
    }

    public function test_each_refusal_code_has_the_status_of_its_type_and_a_meaning(): void
    {
        foreach (self::REFUSALS as $value => $status) {
            $code = RefusalCode::from($value);
            $this->assertSame($status, RefusalResponse::statusOf($code->type()), $value);
            $this->assertNotFalse((new \ReflectionEnumBackedCase(RefusalCode::class, $code->name))->getDocComment(), $value);
        }
    }

    public function test_the_two_hooks_the_origin_the_type_of_invoice_and_the_tag(): void
    {
        $this->assertSame(['registration.confirmed', 'registration.canceled'], [HookName::RegistrationConfirmed->value, HookName::RegistrationCanceled->value]);
        $this->assertSame(HookArea::Events, HookName::RegistrationConfirmed->area());
        $this->assertSame(HookArea::Events, HookName::RegistrationCanceled->area());
        $this->assertSame('eventRegistration', PaymentsChargeOrigin::EventRegistration->value);
        $this->assertSame('registration', LedgerInvoiceType::Registration->value);
        $this->assertNotSame('', trim(ContractFrame::TAGS['registrations']['description']));
    }

    public function test_the_terms_start_at_a_day_before_and_nothing_after_and_no_agreement_is_named(): void
    {
        $declared = $this->app->make(SettingDeclarations::class)->all();
        $this->assertSame(24, $declared[EventTermsSettings::CANCEL_HOURS_BEFORE]->default);
        $this->assertSame(0, $declared[EventTermsSettings::REFUND_AFTER_DEADLINE]->default);
    }
}
