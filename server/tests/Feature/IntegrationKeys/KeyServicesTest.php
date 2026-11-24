<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\IntegrationKeyVerifier;
use App\Contracts\People\Suspensions;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Services\IntegrationKeys\KeyGrantRules;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\IntegrationKeys\KeyText;
use App\Support\Refusal;

/**
 * The part's services asked directly (docs/design.md PRM-12, PRM-14, API-17, API-22): the rules of
 * making a key answer each refusal in their order, and the verifier answers a live key and nothing
 * for every other text, an unknown short id among them.
 */
final class KeyServicesTest extends IntegrationKeysTestCase
{
    public function test_the_grant_rules_answer_each_refusal_in_their_order(): void
    {
        $plain = $this->admin();
        $reader = $this->admin(self::everyPermissionOf([Area::System, Area::Members]));
        $exporter = $this->admin([...self::everyPermissionOf([Area::System, Area::Members]), Permission::ReportsReportRunExportPersonalData, Permission::SystemCallerAddressState]);
        $rules = $this->app->make(KeyGrantRules::class);
        $soon = now()->addDay()->toDateTimeImmutable();
        $as = fn (array $admin): Caller => $this->callers->caller($admin['person']);

        $this->assertSame('malformed', $this->code($rules->typeOf($as($exporter), [Permission::SystemCallerAddressState, Permission::SystemJobView, Permission::SystemScheduledJobView], $soon)));
        $this->assertSame('permissionNotHeld', $this->code($rules->typeOf($as($plain), [Permission::MembersPersonIdentify, Permission::MembersPersonListView], $soon)));
        $this->assertSame('exportPermissionNeeded', $this->code($rules->typeOf($as($reader), [Permission::MembersPersonIdentify, Permission::MembersPersonListView], $soon)));
        $this->assertSame('endDateNeeded', $this->code($rules->typeOf($as($exporter), [Permission::MembersPersonIdentify, Permission::MembersPersonListView], null)));
        $this->assertSame(IntegrationKeyType::General, $rules->typeOf($as($exporter), [Permission::MembersPersonIdentify, Permission::MembersPersonListView], $soon));
        $this->assertSame(IntegrationKeyType::General, $rules->typeOf($as($plain), [Permission::SystemJobView, Permission::SystemScheduledJobView], null), 'A key that reads no personal data needs no end.');
        $this->assertSame(IntegrationKeyType::Frontend, $rules->typeOf($as($exporter), [Permission::SystemCallerAddressState], null));
    }

    public function test_the_grant_rules_answer_a_person_named_on_the_command_line_from_their_roles(): void
    {
        $plain = $this->admin(self::everyPermissionOf([Area::System], [Permission::SystemIntegrationKeyCreate]));
        $maker = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState]);
        $suspended = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState]);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Suspensions::class)->suspend($suspended['person'], 'A test of suspension', ActedBy::person($maker['person'])));
        $rules = $this->app->make(KeyGrantRules::class);

        $this->assertSame(IntegrationKeyType::Frontend, $rules->typeForNamedMaker($maker['person'], [Permission::SystemCallerAddressState], null));
        $this->assertSame('permissionMissing', $this->code($rules->typeForNamedMaker($plain['person'], [Permission::SystemJobView, Permission::SystemScheduledJobView], null)), 'Every other permission of the system does not give making keys.');
        $this->assertSame('permissionNotHeld', $this->code($rules->typeForNamedMaker($suspended['person'], [Permission::SystemCallerAddressState], null)));
        $this->assertSame('permissionNotHeld', $this->code($rules->typeForNamedMaker($maker['person'], [Permission::MembersPersonIdentify, Permission::MembersPersonListView], now()->addDay()->toDateTimeImmutable())));
    }

    public function test_the_verifier_answers_a_live_key_and_nothing_for_any_other_text(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $verifier = $this->app->make(IntegrationKeyVerifier::class);
        $text = KeyText::parse($made['key']);
        $this->assertInstanceOf(KeyText::class, $text);

        $this->assertSame($made['id'], $verifier->verify($made['key'], $this->address, null)?->id->value);
        $this->assertNull($verifier->verify(KeyText::PREFIX.strrev($text->shortId).'_'.$text->secret, $this->address, null), 'A short id that names no key.');
        $this->assertNull($verifier->verify(KeyText::PREFIX.$text->shortId.'_'.strrev($text->secret), $this->address, null), 'A wrong secret.');
        $this->assertNull($verifier->verify(substr($made['key'], 0, -1), $this->address, null), 'Not the shape of a key.');
        $this->callOperation('DELETE', '/api/v1/integrationKeys/'.$made['id'], headers: $this->withTagOf('/api/v1/integrationKeys/'.$made['id'], $admin['headers']))->assertStatus(200);
        $this->assertNull($verifier->verify($made['key'], $this->address, null), 'A revoked key.');
    }

    /**
     * The code of a refusal, failing the test for anything else.
     *
     * @param  IntegrationKeyType|Refusal  $answer  What the rules answered.
     */
    private function code(IntegrationKeyType|Refusal $answer): string
    {
        $this->assertInstanceOf(Refusal::class, $answer);

        return $answer->codeText();
    }
}
