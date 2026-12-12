<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendReauthentication;

use App\Enums\Catalogue\Reauthentication as ReauthenticationDeclaration;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignInPages\Reauthenticating;
use App\Support\Api\OperationDeclarations;
use Illuminate\Routing\Router;
use Tests\ApiTestCase;

/**
 * The reauthentication for a change of a person's own password or sign-in address also asks the password in use
 * (docs/design.md SEC-59): a signed-in browser and one recovery code never move a person's sign-in
 * address, and each change the list in {@see Reauthenticating} names is an operation that asks a reauthentication each
 * time, so a name dropped from the list or an operation renamed is found here.
 */
final class PasswordInUseTest extends FrontendReauthenticationTestCase
{
    public function test_a_reauthentication_for_a_change_of_the_own_sign_in_address_asks_the_password_in_use_beside_the_second_factor(): void
    {
        $browser = $this->browser(secondFactor: true);
        $person = $browser['person'];
        $codes = $this->recoveryCodes($person);
        $factors = $this->app->make(SecondFactorService::class);
        $begun = $this->begin($browser, 'requestOwnSignInAddressChange', ['personId' => $person->public_id]);
        $reauthenticationId = (string) $begun->json('id');

        $none = $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'recoveryCode', 'answer' => $codes[0]]);
        $wrong = $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'recoveryCode', 'answer' => $codes[0], 'passwordInUse' => 'not the password in use']);
        $unused = $factors->unusedRecoveryCodes($person);
        $right = $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'recoveryCode', 'answer' => $codes[0], 'passwordInUse' => self::PASSWORD]);

        $this->assertTrue($begun->json('passwordInUse'), 'Beginning says the password in use is asked.');
        foreach ([$none, $wrong] as $refused) {
            $refused->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
            $this->assertSame([Reauthenticating::PASSWORD_IN_USE_FIELD], array_keys((array) $refused->json('error.fields')));
        }
        $this->assertSame(count($codes), $unused, 'The recovery code is not spent while the password in use is missing or wrong.');
        $right->assertStatus(204);
        $this->assertNotNull($this->reauthentication($reauthenticationId)->given_at);
        $this->assertSame(count($codes) - 1, $factors->unusedRecoveryCodes($person));
        $this->callOperation('POST', "/api/v1/people/{$person->public_id}/ownSignInAddressChanges", ['address' => 'moved-here@example.org'], $this->frontend->headers($browser['handle'], $browser['token']))
            ->assertStatus(202);
    }

    public function test_each_change_that_asks_the_password_in_use_is_an_operation_that_asks_a_reauthentication_each_time(): void
    {
        $declarations = $this->app->make(OperationDeclarations::class);
        $asked = [];
        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            $operationId = $declarations->isOperation($route) ? $declarations->operationId($route) : null;
            if ($operationId !== null && isset(Reauthenticating::PASSWORD_IN_USE[$operationId])) {
                $asked[$operationId] = $declarations->read($route)->reauthentication;
            }
        }

        $this->assertSame(['changeOwnPassword', 'requestOwnSignInAddressChange'], array_keys(Reauthenticating::PASSWORD_IN_USE), 'The list names both changes.');
        ksort($asked);
        $this->assertSame(['changeOwnPassword' => ReauthenticationDeclaration::Each, 'requestOwnSignInAddressChange' => ReauthenticationDeclaration::Each], ApiTestCase::withoutTags($asked));
    }
}
