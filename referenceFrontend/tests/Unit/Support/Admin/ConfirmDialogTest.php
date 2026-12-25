<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\AuthenticationWay;
use App\ApiClient\BegunReauthentication;
use App\ApiClient\SecondFactorAgain;
use App\ApiClient\SecondFactorAgainState;
use App\Support\Admin\ConfirmDialog;
use App\Support\Admin\PendingReauthentication;
use App\Support\Admin\ReauthenticationType;
use App\Support\Api\ShownRefusal;
use PHPUnit\Framework\TestCase;

/**
 * The dialog that confirms it is you offers a begun reauthentication's known ways, a passkey only with its challenge,
 * names the person's own record as the page names it, and is not read back where it would send the answer off the
 * frontend (SEC-59).
 */
final class ConfirmDialogTest extends TestCase
{
    public function test_a_begun_reauthentication_offers_its_known_ways_and_a_passkey_only_with_its_challenge(): void
    {
        $begun = new BegunReauthentication('Proof01', '"rff4110582aaa1982cd7727bbcd0d8073"', 'Remove a key.', ['Door reader'], [AuthenticationWay::PasskeyOrSecurityKey, 'aWayANewerServerOffers', AuthenticationWay::RecoveryCode, AuthenticationWay::EmailedLink], true, null, true, new \DateTimeImmutable);

        $dialog = ConfirmDialog::begun('state', self::form(), '/admin/keys', '/admin/keys/k/revocation', $begun, new ShownRefusal('invalidArgument', 'That did not work.', ['answer' => 'Not that code.']));

        $this->assertSame(['recoveryCode', 'emailedLink'], $dialog->ways);
        $this->assertNull($dialog->passkeyOptions);
        $this->assertSame(['Remove a key.', ['Door reader'], true, true], [$dialog->action, $dialog->records, $dialog->passwordInUse, $dialog->elsewhere]);
        $this->assertSame(['That did not work.', ['Not that code.']], [$dialog->error, $dialog->errorFields]);
        $this->assertEquals($dialog, ConfirmDialog::fromStored($dialog->toArray()));
    }

    public function test_a_passkey_challenge_travels_as_json_and_the_second_factor_never_offers_a_link(): void
    {
        $again = new SecondFactorAgain(SecondFactorAgainState::Ask, [AuthenticationWay::PasskeyOrSecurityKey, AuthenticationWay::EmailedLink], ['challenge' => 'abc/def'], false);

        $dialog = ConfirmDialog::begun('state', self::form(ReauthenticationType::SecondFactor), '/admin', '/admin/roles', $again);

        $this->assertSame(['passkeyOrSecurityKey'], $dialog->ways);
        $this->assertSame('{"challenge":"abc/def"}', $dialog->passkeyOptions);
        $this->assertNull($dialog->action);
        $this->assertFalse($dialog->setUpDue);
        $this->assertTrue(ConfirmDialog::begun('s', self::form(ReauthenticationType::SecondFactor), '/admin', '/a', new SecondFactorAgain(SecondFactorAgainState::SetUpDue, [], null, false))->setUpDue);
    }

    public function test_the_persons_own_record_is_named_as_the_pages_name_it_and_never_by_its_id(): void
    {
        $begun = new BegunReauthentication('Proof01', '"rff4110582aaa1982cd7727bbcd0d8073"', 'Create a personal access token.', ['Person01', 'Another record'], [AuthenticationWay::RecoveryCode], false, null, false, new \DateTimeImmutable);

        $dialog = ConfirmDialog::begun('state', self::form(), '/portal/security', '/portal/security/personal-tokens', $begun);

        $this->assertSame([ConfirmDialog::OWN_RECORD, 'Another record'], $dialog->records);
        $this->assertSame(['Your own account', 'Person02'], ConfirmDialog::recordsFor(['Person01', 'Person02'], 'Person01'));
        $this->assertSame(['Person01'], ConfirmDialog::recordsFor(['Person01'], null), 'Nobody known, nothing renamed.');
    }

    public function test_one_that_would_send_the_answer_off_the_frontend_is_not_read_back(): void
    {
        $stored = (new ConfirmDialog('state', ReauthenticationType::Reauthentication, '/admin', '/a', 'POST'))->toArray();

        $this->assertNull(ConfirmDialog::fromStored(['sendTo' => '//other.example/a'] + $stored));
        $this->assertNull(ConfirmDialog::fromStored(['shownAt' => 'https://other.example/'] + $stored));
        $this->assertNull(ConfirmDialog::fromStored(['type' => 'somethingElse'] + $stored));
        $this->assertNull(ConfirmDialog::fromStored(['state' => 7] + $stored));
    }

    /**
     * A form that waits.
     *
     * @param  ReauthenticationType  $type  What it waits for.
     */
    private static function form(ReauthenticationType $type = ReauthenticationType::Reauthentication): PendingReauthentication
    {
        return new PendingReauthentication('anOperation', 'POST', '/a', [], null, null, null, [], 'Person01', $type);
    }
}
