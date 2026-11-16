<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\BegunFreshProof;
use App\ApiClient\ProofWay;
use App\ApiClient\SecondFactorAgain;
use App\ApiClient\SecondFactorAgainState;
use App\Support\Admin\ConfirmDialog;
use App\Support\Admin\PendingProof;
use App\Support\Admin\ProofType;
use App\Support\Api\ShownRefusal;
use PHPUnit\Framework\TestCase;

final class ConfirmDialogTest extends TestCase
{
    public function test_a_begun_proof_offers_its_known_ways_and_a_passkey_only_with_its_challenge(): void
    {
        $begun = new BegunFreshProof('Proof01', 'Remove a key.', ['Door reader'], [ProofWay::PasskeyOrSecurityKey, 'aWayANewerServerOffers', ProofWay::RecoveryCode, ProofWay::EmailedLink], true, null, true, new \DateTimeImmutable);

        $dialog = ConfirmDialog::begun('state', self::form(), '/admin/keys', '/admin/keys/k/revocation', $begun, new ShownRefusal('malformed', 'That did not work.', ['answer' => 'Not that code.']));

        $this->assertSame(['recoveryCode', 'emailedLink'], $dialog->ways);
        $this->assertNull($dialog->passkeyOptions);
        $this->assertSame(['Remove a key.', ['Door reader'], true, true], [$dialog->action, $dialog->records, $dialog->passwordInUse, $dialog->elsewhere]);
        $this->assertSame(['That did not work.', ['Not that code.']], [$dialog->error, $dialog->errorFields]);
        $this->assertEquals($dialog, ConfirmDialog::fromStored($dialog->toArray()));
    }

    public function test_a_passkey_challenge_travels_as_json_and_the_second_factor_never_offers_a_link(): void
    {
        $again = new SecondFactorAgain(SecondFactorAgainState::Ask, [ProofWay::PasskeyOrSecurityKey, ProofWay::EmailedLink], ['challenge' => 'abc/def'], false);

        $dialog = ConfirmDialog::begun('state', self::form(ProofType::SecondFactor), '/admin', '/admin/roles', $again);

        $this->assertSame(['passkeyOrSecurityKey'], $dialog->ways);
        $this->assertSame('{"challenge":"abc/def"}', $dialog->passkeyOptions);
        $this->assertNull($dialog->action);
        $this->assertFalse($dialog->setUpDue);
        $this->assertTrue(ConfirmDialog::begun('s', self::form(ProofType::SecondFactor), '/admin', '/a', new SecondFactorAgain(SecondFactorAgainState::SetUpDue, [], null, false))->setUpDue);
    }

    public function test_the_persons_own_record_is_named_as_the_pages_name_it_and_never_by_its_id(): void
    {
        $begun = new BegunFreshProof('Proof01', 'Make a personal token.', ['Person01', 'Another record'], [ProofWay::RecoveryCode], false, null, false, new \DateTimeImmutable);

        $dialog = ConfirmDialog::begun('state', self::form(), '/portal/security', '/portal/security/personalTokens', $begun);

        $this->assertSame([ConfirmDialog::OWN_RECORD, 'Another record'], $dialog->records);
        $this->assertSame(['Your own account', 'Person02'], ConfirmDialog::recordsFor(['Person01', 'Person02'], 'Person01'));
        $this->assertSame(['Person01'], ConfirmDialog::recordsFor(['Person01'], null), 'Nobody known, nothing renamed.');
    }

    public function test_one_that_would_send_the_answer_off_the_frontend_is_not_read_back(): void
    {
        $stored = (new ConfirmDialog('state', ProofType::FreshProof, '/admin', '/a', 'POST'))->toArray();

        $this->assertNull(ConfirmDialog::fromStored(['sendTo' => '//other.example/a'] + $stored));
        $this->assertNull(ConfirmDialog::fromStored(['shownAt' => 'https://other.example/'] + $stored));
        $this->assertNull(ConfirmDialog::fromStored(['type' => 'somethingElse'] + $stored));
        $this->assertNull(ConfirmDialog::fromStored(['state' => 7] + $stored));
    }

    /**
     * A form that waits.
     *
     * @param  ProofType  $type  What it waits for.
     */
    private static function form(ProofType $type = ProofType::FreshProof): PendingProof
    {
        return new PendingProof('anOperation', 'POST', '/a', [], null, null, null, [], 'Person01', $type);
    }
}
