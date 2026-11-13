<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\IntegrationKeyVerifier;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyKind;
use App\Services\IntegrationKeys\KeyGrantRules;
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
        $reader = $this->admin([Area::System->value => Level::Manage, Area::Members->value => Level::View]);
        $exporter = $this->admin([Area::System->value => Level::Manage, Area::Members->value => Level::View], [Permission::ReportsPersonalDataExport, Permission::SystemCallerAddressState]);
        $rules = $this->app->make(KeyGrantRules::class);
        $soon = now()->addDay()->toDateTimeImmutable();
        $as = fn (array $admin): Caller => $this->callers->caller($admin['person']);

        $this->assertSame('malformed', $this->code($rules->kindOf($as($exporter), [Permission::SystemCallerAddressState, Permission::SystemJobView], $soon)));
        $this->assertSame('personOnlyPermission', $this->code($rules->kindOf($as($exporter), [Permission::MembersPersonList, Permission::SystemGlobalAdmin], $soon)));
        $this->assertSame('permissionNotHeld', $this->code($rules->kindOf($as($plain), [Permission::MembersPersonList], $soon)));
        $this->assertSame('exportPermissionNeeded', $this->code($rules->kindOf($as($reader), [Permission::MembersPersonList], $soon)));
        $this->assertSame('endDateNeeded', $this->code($rules->kindOf($as($exporter), [Permission::MembersPersonList], null)));
        $this->assertSame(IntegrationKeyKind::General, $rules->kindOf($as($exporter), [Permission::MembersPersonList], $soon));
        $this->assertSame(IntegrationKeyKind::General, $rules->kindOf($as($plain), [Permission::SystemJobView], null), 'A key that reads no personal data needs no end.');
        $this->assertSame(IntegrationKeyKind::Frontend, $rules->kindOf($as($exporter), [Permission::SystemCallerAddressState], null));
    }

    public function test_the_verifier_answers_a_live_key_and_nothing_for_any_other_text(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view']);
        $verifier = $this->app->make(IntegrationKeyVerifier::class);
        $text = KeyText::parse($made['key']);
        $this->assertInstanceOf(KeyText::class, $text);

        $this->assertSame($made['id'], $verifier->verify($made['key'], $this->address)?->id->value);
        $this->assertNull($verifier->verify(KeyText::PREFIX.strrev($text->shortId).'_'.$text->secret, $this->address), 'A short id that names no key.');
        $this->assertNull($verifier->verify(KeyText::PREFIX.$text->shortId.'_'.strrev($text->secret), $this->address), 'A wrong secret.');
        $this->assertNull($verifier->verify(substr($made['key'], 0, -1), $this->address), 'Not the shape of a key.');
        $this->callOperation('DELETE', '/api/v1/integrationKeys/'.$made['id'], headers: $admin['headers'])->assertStatus(204);
        $this->assertNull($verifier->verify($made['key'], $this->address), 'A revoked key.');
    }

    /**
     * The code of a refusal, failing the test for anything else.
     *
     * @param  IntegrationKeyKind|Refusal  $answer  What the rules answered.
     */
    private function code(IntegrationKeyKind|Refusal $answer): string
    {
        $this->assertInstanceOf(Refusal::class, $answer);

        return $answer->codeText();
    }
}
