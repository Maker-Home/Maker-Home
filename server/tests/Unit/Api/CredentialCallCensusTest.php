<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use Tests\Support\Api\CredentialCallCensus;
use Tests\TestCase;

/**
 * Every place in the server's code that changes how a person signs in or makes a credential is a row of
 * the census, with its operation and its reason (docs/design.md API-18, API-22, PRM-14), and a call added
 * anywhere fails until it is reviewed.
 */
final class CredentialCallCensusTest extends TestCase
{
    /** The sample callers the census is shown to refuse, under server/. */
    private const string SAMPLES = 'tests/Support/Api/CredentialCallers';

    public function test_every_call_that_changes_how_a_person_signs_in_or_makes_a_credential_is_a_row_of_the_census(): void
    {
        $this->assertSame([], CredentialCallCensus::findings(CredentialCallCensus::FOLDERS));
    }

    public function test_the_census_fails_a_new_caller_a_second_call_a_row_whose_call_is_gone_and_a_row_without_its_reason(): void
    {
        $rows = CredentialCallCensus::ROWS;
        $rows[] = ['PersonalTokenService::make', self::SAMPLES.'/RenamesSample.php', 1, 'renameSample', ''];
        $rows[] = ['Passwords::set', self::SAMPLES.'/RenamesSample.php', 1, 'renameSample', 'A row of this test.'];

        $findings = CredentialCallCensus::findings([...CredentialCallCensus::FOLDERS, self::SAMPLES], $rows);

        $this->assertSame([
            self::SAMPLES.'/GivesSampleAddress.php: calls IntegrationKeyService::replace, which changes how a person signs in or makes a credential, and has no census row with its operation and reason',
            self::SAMPLES.'/GivesSampleAddress.php: calls SignInAddressRepository::changeOwnAddress, which changes how a person signs in or makes a credential, and has no census row with its operation and reason',
            self::SAMPLES.'/RenamesSample.php: calls PersonalTokenService::make 2 times, where its census row says 1: each call is reviewed',
            'the census row of Passwords::set in '.self::SAMPLES.'/RenamesSample.php names no call there, so it goes',
            'the census row of PersonalTokenService::make in '.self::SAMPLES.'/RenamesSample.php names no operation or gives no reason',
        ], $findings);
    }
}
