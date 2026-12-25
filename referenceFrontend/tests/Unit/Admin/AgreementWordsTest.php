<?php

declare(strict_types=1);

namespace Tests\Unit\Admin;

use App\Http\Controllers\Admin\Documents\AgreementInput;
use App\Support\Admin\AgreementWords;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * An agreement's lifetime, hold and paragraphs in plain words, and the expiry question's answer by what was ticked.
 */
final class AgreementWordsTest extends TestCase
{
    public function test_an_agreements_lifetime_hold_and_paragraphs_are_said_plainly(): void
    {
        $this->assertSame('A signature never expires.', AgreementWords::lifetime(null));
        $this->assertSame('A signature counts for 1 day.', AgreementWords::lifetime(1));
        $this->assertSame('A signature counts for 30 days.', AgreementWords::lifetime(30));
        $this->assertSame('Holds no membership.', AgreementWords::holds(null));
        $day = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d');
        $this->assertSame('Holds a membership until it is signed, from '.(new \DateTimeImmutable($day))->format('j M Y').'.', AgreementWords::holds($day));
        $this->assertSame('Holds a membership until it is signed, from not a day.', AgreementWords::holds('not a day'));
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
