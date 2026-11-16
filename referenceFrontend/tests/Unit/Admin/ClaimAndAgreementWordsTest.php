<?php

declare(strict_types=1);

namespace Tests\Unit\Admin;

use App\ApiClient\ClaimHeldBack;
use App\ApiClient\ClaimRunPeople;
use App\ApiClient\ClaimState;
use App\ApiClient\ClaimStateEntry;
use App\ApiClient\PersonSummary;
use App\Http\Controllers\Admin\Agreements\AgreementInput;
use App\Support\Admin\AgreementWords;
use App\Support\Admin\ClaimWords;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

final class ClaimAndAgreementWordsTest extends TestCase
{
    public function test_every_claim_state_and_reason_has_words_and_a_newer_one_is_read_as_words(): void
    {
        foreach (ClaimState::cases() as $state) {
            $this->assertDoesNotMatchRegularExpression('/[A-Z].*[A-Z]|^[a-z]/', ClaimWords::state($state), 'No raw value: '.$state->value);
        }
        $this->assertSame('Link ran out', ClaimWords::state(ClaimState::LinkRanOut));
        $this->assertSame('Waiting for review', ClaimWords::state('waitingForReview'));
        $this->assertSame('No email address on file', ClaimWords::heldBack(ClaimHeldBack::NoAddressOnFile));
        $this->assertSame('May not sign in now', ClaimWords::heldBack(ClaimHeldBack::MayNotSignIn));
        $this->assertSame('Banned here', ClaimWords::heldBack('bannedHere'));
        $this->assertSame('people nobody has invited yet and people whose link ran out', ClaimWords::sentTo(ClaimRunPeople::Either));
        $this->assertSame('People whose link ran out', ClaimWords::whom(ClaimRunPeople::LinkRanOut));
    }

    public function test_a_link_is_offered_only_to_a_person_nobody_invited_or_whose_link_ran_out(): void
    {
        $offered = [];
        foreach (ClaimState::cases() as $state) {
            $label = ClaimWords::sendLabel(new ClaimStateEntry(new PersonSummary('Kq7mZx2NvR9tLb4WpY8sHd', 'Example Person'), $state, null, null, null));
            if ($label !== null) {
                $offered[$state->value] = $label;
            }
        }

        $this->assertSame(['linkRanOut' => 'Send a new link', 'notInvited' => 'Send the link'], $offered);
    }

    public function test_an_agreements_lifetime_hold_and_paragraphs_are_said_plainly(): void
    {
        $this->assertSame('For good', AgreementWords::lifetime(null));
        $this->assertSame('For 1 day', AgreementWords::lifetime(1));
        $this->assertSame('For 30 days', AgreementWords::lifetime(30));
        $this->assertSame('No', AgreementWords::holds(null));
        $day = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d');
        $this->assertSame('From '.(new \DateTimeImmutable($day))->format('F j, Y'), AgreementWords::holds($day));
        $this->assertSame('From not a day', AgreementWords::holds('not a day'));
        $this->assertSame(['One.', 'Two.', 'Three.'], AgreementWords::paragraphs("One.\r\n\r\n  Two.  \nThree.\n"));
    }

    public function test_the_expiry_question_answers_none_for_no_the_days_for_yes_and_a_refusal_for_yes_without_a_number(): void
    {
        $this->assertNull(AgreementInput::lifetime(Request::create('/', 'POST', ['signaturesExpire' => 'no', 'signatureLifetimeDays' => '30'])));
        $this->assertNull(AgreementInput::lifetime(Request::create('/', 'POST', [])), 'Nothing chosen means no.');
        $this->assertSame(30, AgreementInput::lifetime(Request::create('/', 'POST', ['signaturesExpire' => 'yes', 'signatureLifetimeDays' => '30'])));
        $blank = AgreementInput::lifetime(Request::create('/', 'POST', ['signaturesExpire' => 'yes', 'signatureLifetimeDays' => '']));
        $this->assertInstanceOf(ShownRefusal::class, $blank);
        $this->assertTrue($blank->concerns('signatureLifetimeDays'));
        $this->assertInstanceOf(ShownRefusal::class, AgreementInput::lifetime(Request::create('/', 'POST', ['signaturesExpire' => 'yes', 'signatureLifetimeDays' => 'a year'])));
    }
}
