<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\KeyPermissions;
use App\Contracts\Permissions\ScopeSubjects;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Services\Permissions\PermissionFunction;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Tests\Feature\Permissions\PermissionsTestCase;
use Tests\Support\Permissions\FixedKeyPermissions;
use Tests\Support\Permissions\FixedScopeSubjects;

/**
 * A single-purpose link's token that names no person, sent beside an integration key (docs/design.md
 * R56, API-19, API-24, PRM-11): the token reaches its subject alone, and nothing the key was given, at the
 * operation, at the record and at the classes it sees, so a key never widens a link.
 */
final class LinkTokenBesideKeyTest extends PermissionsTestCase
{
    public function test_a_token_with_no_person_beside_a_key_reaches_its_subject_and_nothing_the_key_was_given(): void
    {
        $keyId = $this->ids->next();
        $this->app->instance(KeyPermissions::class, new FixedKeyPermissions([$keyId->value => [Permission::SystemBlockedAddressView, Permission::SystemSecurityEventView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyInvoiceView]]));
        $subjects = new FixedScopeSubjects;
        $this->app->instance(ScopeSubjects::class, $subjects);
        $this->app->forgetInstance(PermissionAnswer::class);
        $this->app->forgetInstance(PermissionFunction::class);
        $answers = $this->app->make(PermissionAnswer::class);
        $subject = $this->person();
        $other = $this->person();
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $keyId);
        $beside = new Caller(CredentialType::Link, null, $this->ids->next(), [TokenScope::SubscriptionsLink], $keyId);
        $subjects->issue($beside, $subject);

        $this->assertTrue($answers->forRecord($key, Permission::MembersPersonView, $other), 'The key alone reaches the other person.');
        $this->assertTrue($answers->forOperation($key, Permission::SystemSecurityEventView), 'The key alone holds what it was given.');

        $this->assertRefusedWith('permissionMissing', $answers->forOperation($beside, Permission::SystemSecurityEventView));
        $this->assertRefusedWith('permissionMissing', $answers->forOperation($beside, Permission::MembersPersonView));
        $this->assertTrue($answers->forOperation($beside, Permission::MoneyInvoiceView, Permission::MoneyInvoiceMineView));
        $this->assertTrue($answers->forRecord($beside, [Permission::MoneyInvoiceView, Permission::MoneyInvoiceMineView], $subject), 'It reaches its subject.');
        $this->assertNotTrue($answers->forRecord($beside, [Permission::MoneyInvoiceView, Permission::MoneyInvoiceMineView], $other), 'It reaches nothing the key reaches.');
        $this->assertNotTrue($answers->forRecord($beside, Permission::MembersPersonView, $other));
        $this->assertSame([], $answers->visibleClasses($beside, $other->publicId()), 'It sees nothing of the other person.');
    }

    /**
     * Fail unless an answer is a refusal with the code.
     *
     * @param  string  $code  The code.
     * @param  true|Refusal  $answer  The answer.
     */
    private function assertRefusedWith(string $code, true|Refusal $answer): void
    {
        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame($code, $answer->code->value);
    }
}
