<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\BegunFreshProof;
use App\ApiClient\ProofWay;
use App\ApiClient\SecondFactorAgain;
use App\ApiClient\SecondFactorAgainState;
use App\Support\Admin\ConfirmDialog;
use App\Support\Admin\PendingProof;
use App\Support\Admin\ProofKind;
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

        $dialog = ConfirmDialog::begun('state', self::form(ProofKind::SecondFactor), '/admin', '/admin/roles', $again);

        $this->assertSame(['passkeyOrSecurityKey'], $dialog->ways);
        $this->assertSame('{"challenge":"abc/def"}', $dialog->passkeyOptions);
        $this->assertNull($dialog->action);
        $this->assertFalse($dialog->setUpDue);
        $this->assertTrue(ConfirmDialog::begun('s', self::form(ProofKind::SecondFactor), '/admin', '/a', new SecondFactorAgain(SecondFactorAgainState::SetUpDue, [], null, false))->setUpDue);
    }

    public function test_a_link_sent_offers_no_other_way(): void
    {
        $dialog = (new ConfirmDialog('state', ProofKind::FreshProof, '/admin', '/a', 'POST', 'Do it.', [], ['password', 'emailedLink'], true))->withLinkSent();

        $this->assertSame([[], false, true, 'Do it.'], [$dialog->ways, $dialog->passwordInUse, $dialog->linkSent, $dialog->action]);
    }

    public function test_one_that_would_send_the_answer_off_the_frontend_is_not_read_back(): void
    {
        $stored = (new ConfirmDialog('state', ProofKind::FreshProof, '/admin', '/a', 'POST'))->toArray();

        $this->assertNull(ConfirmDialog::fromStored(['sendTo' => '//other.example/a'] + $stored));
        $this->assertNull(ConfirmDialog::fromStored(['shownAt' => 'https://other.example/'] + $stored));
        $this->assertNull(ConfirmDialog::fromStored(['kind' => 'somethingElse'] + $stored));
        $this->assertNull(ConfirmDialog::fromStored(['state' => 7] + $stored));
    }

    /**
     * A form that waits.
     *
     * @param  ProofKind  $kind  What it waits for.
     */
    private static function form(ProofKind $kind = ProofKind::FreshProof): PendingProof
    {
        return new PendingProof('anOperation', 'POST', '/a', [], null, null, null, [], 'Person01', $kind);
    }
}
