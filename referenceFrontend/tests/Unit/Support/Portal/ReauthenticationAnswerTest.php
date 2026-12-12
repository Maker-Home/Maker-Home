<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Portal;

use App\ApiClient\AnswerReauthenticationRequestWay;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\ReauthenticationAnswer;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * The reauthentication a portal security form answers (App\Support\Portal\ReauthenticationAnswer): the way pressed or the
 * first offered that was typed, the password in use beside any way but the password, nothing for a form
 * that answered no way, and the server's refusal named by the page's fields.
 */
final class ReauthenticationAnswerTest extends TestCase
{
    public function test_the_first_way_offered_that_was_typed_is_the_answer_with_the_password_in_use_beside(): void
    {
        $answer = ReauthenticationAnswer::fromForm(self::form(['ways' => ['authenticatorCode', 'recoveryCode'], 'code' => '', 'recoveryCode' => 'abcd-efgh', 'passwordInUse' => 'inUse']));

        $this->assertNotNull($answer);
        $this->assertSame('theReauthentication', $answer->reauthenticationId);
        $this->assertSame(AnswerReauthenticationRequestWay::RecoveryCode, $answer->way);
        $this->assertSame(['way' => 'recoveryCode', 'answer' => 'abcd-efgh', 'passwordInUse' => 'inUse'], $answer->request()->toArray());
    }

    public function test_the_password_as_the_way_is_the_answer_and_is_not_sent_twice(): void
    {
        $answer = ReauthenticationAnswer::fromForm(self::form(['ways' => ['password', 'emailedLink'], 'passwordInUse' => 'inUse']));

        $this->assertNotNull($answer);
        $this->assertSame(['way' => 'password', 'answer' => 'inUse'], $answer->request()->toArray());
    }

    public function test_a_pressed_way_wins_over_a_typed_one(): void
    {
        $answer = ReauthenticationAnswer::fromForm(self::form(['ways' => ['authenticatorCode', 'passkeyOrSecurityKey'], 'way' => 'passkeyOrSecurityKey', 'answer' => '{"id":"x"}', 'code' => '123456']));

        $this->assertNotNull($answer);
        $this->assertSame(AnswerReauthenticationRequestWay::PasskeyOrSecurityKey, $answer->way);
        $this->assertSame('{"id":"x"}', $answer->answer);
    }

    public function test_a_way_that_was_not_offered_is_never_sent(): void
    {
        $this->assertNull(ReauthenticationAnswer::fromForm(self::form(['ways' => ['recoveryCode'], 'way' => 'passkeyOrSecurityKey', 'answer' => '{"id":"x"}', 'code' => '123456'])));
    }

    public function test_a_form_that_answered_no_way_or_names_no_reauthentication_gives_none(): void
    {
        $this->assertNull(ReauthenticationAnswer::fromForm(self::form(['ways' => ['password', 'emailedLink'], 'passwordInUse' => ''])));
        $this->assertNull(ReauthenticationAnswer::fromForm(Request::create('/form', 'POST', ['ways' => ['recoveryCode'], 'recoveryCode' => 'abcd-efgh'])));
    }

    public function test_a_refusal_names_the_pages_fields(): void
    {
        $answer = ReauthenticationAnswer::fromForm(self::form(['ways' => ['authenticatorCode'], 'code' => '000000']));
        $this->assertNotNull($answer);

        $shown = $answer->onThePage(new ShownRefusal('invalidArgument', 'That did not work.', ['answer' => 'Wrong code.', 'password' => 'Wrong password.', 'other' => 'Other.']));

        $this->assertSame(['code' => 'Wrong code.', 'passwordInUse' => 'Wrong password.', 'other' => 'Other.'], $shown->fields);
        $this->assertSame('That did not work.', $shown->message);
    }

    /**
     * A form posted with the reauthentication's id and these fields.
     *
     * @param  array<string, mixed>  $fields  The fields.
     */
    private static function form(array $fields): Request
    {
        return Request::create('/form', 'POST', ['reauthenticationId' => 'theReauthentication', ...$fields]);
    }
}
