<?php

declare(strict_types=1);

namespace Tests\Unit\Sessions;

use App\Enums\Catalogue\HookArea;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Support\Api\RefusalResponse;
use App\Support\Contract\ContractFrame;
use App\Support\Sessions\SessionTermsSettings;
use App\Support\SettingDeclarations;
use Tests\TestCase;

/**
 * The values registering for a session adds to the catalogues (PRM-1, PRM-2, API-10,
 * `docs/reference/pluginsAndHooks.md`, EVT-3, EVT-7), each whole: where it sits, who is given it, the status it answers with and what it
 * means; with the charge origin, the type of invoice, the tag and the settings.
 */
final class RegistrationsCatalogueTest extends TestCase
{
    /** @var array<string, int> Each refusal code registrations add, with its status. */
    private const array REFUSALS = [
        'sessionFull' => 409,
        'registrationClosed' => 409,
        'alreadyRegistered' => 409,
        'paymentUnderWay' => 409,
        'registrationNotHere' => 422,
        'passNotIssued' => 422,
        'ageLineExcludes' => 422,
    ];

    public function test_a_person_registers_reads_and_cancels_their_own_or_a_childs_an_adult_reads_the_family_accounts_and_a_role_given_the_every_record_keys_reaches_everyones(): void
    {
        $this->assertSame([Relationship::Guardian, Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer], Permission::EventsRegistrationMineCreate->builtInRelationships(), 'Any adult of a household registers its people, and a guardian their child.');
        $this->assertSame([Relationship::Guardian, Relationship::Own, Relationship::Registrar, Relationship::ScopeSubject], Permission::EventsRegistrationMineCancel->builtInRelationships(), 'And whoever registered and paid it, and the link that manages one registration.');
        $this->assertSame([Relationship::Guardian, Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer, Relationship::Registrar, Relationship::ScopeSubject], Permission::EventsRegistrationMineView->builtInRelationships(), 'An adult on a family account reads the others\' registrations, and a person under 18 on it does not.');
        $this->assertSame([Relationship::ScopeSubject], Permission::EventsRegistrationMineConfirmAddress->builtInRelationships(), 'Only the link that proves an address presses its button.');
        $this->assertSame([Relationship::Guardian, Relationship::Own], Permission::EventsRegistrationMineReissuePass->builtInRelationships(), 'A new pass is sent for one\'s own or a child\'s, and never by a link.');
        foreach ([Permission::EventsRegistrationMineCreate, Permission::EventsRegistrationMineCancel, Permission::EventsRegistrationMineView, Permission::EventsRegistrationMineConfirmAddress, Permission::EventsRegistrationMineReissuePass] as $mine) {
            $this->assertFalse($mine->isGrantable(), $mine->value);
        }
        foreach ([Permission::EventsRegistrationCreate, Permission::EventsRegistrationCancel, Permission::EventsRegistrationView, Permission::EventsRegistrationReissuePass] as $everyRecord) {
            $this->assertTrue($everyRecord->isGrantable(), $everyRecord->value);
            $this->assertSame([], $everyRecord->builtInRelationships(), $everyRecord->value);
        }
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
        $this->assertSame('registration', PaymentsChargeOrigin::SessionRegistration->value);
        $this->assertSame('registration', LedgerInvoiceType::Registration->value);
        $this->assertNotSame('', trim(ContractFrame::TAGS['registrations']['description']));
    }

    public function test_the_terms_start_at_a_day_before_and_a_whole_cancellation_fee_after_and_registration_closing_at_the_start(): void
    {
        $declared = $this->app->make(SettingDeclarations::class)->all();
        $this->assertSame(24, $declared[SessionTermsSettings::CANCEL_HOURS_BEFORE]->default);
        $this->assertSame(100, $declared[SessionTermsSettings::CANCELLATION_FEE_PERCENT]->default, 'A cancel after the deadline keeps all of what was paid.');
        $this->assertSame(0, $declared[SessionTermsSettings::REGISTRATION_CLOSES_HOURS_BEFORE]->default);
        $this->assertFalse($declared[SessionTermsSettings::KEEPS_MATERIALS_FEE]->default, 'A cancel after the deadline gives back the materials fee less the cancellation fee.');
    }
}
