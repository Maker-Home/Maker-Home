<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

use App\Services\SignInPages\SignInFlows;
use Illuminate\Support\Str;

/**
 * No telling who is on file through a first-party frontend (docs/design.md SEC-16): a wrong password for
 * an address on file, an address nobody has, and a person with no password are answered with the same
 * status, the same body and the same headers that a person reads, after the same work, one check of a
 * hash; and nothing is signed in.
 */
final class SameAnswerTest extends FrontendSignInTestCase
{
    public function test_a_wrong_password_an_unknown_address_and_no_password_are_answered_the_same_after_the_same_work(): void
    {
        $known = $this->people->withSignIn();
        $this->givePassword($known);
        $withoutPassword = $this->people->withSignIn();
        $responses = [];
        $checks = [];
        foreach ([$this->addressOf($known), 'nobody-'.Str::lower(Str::random(10)).'@example.org', $this->addressOf($withoutPassword)] as $address) {
            $this->hasher->checks = 0;
            $responses[] = $this->seen($this->signIn($address, 'not the password of anybody'));
            $checks[] = $this->hasher->checks;
        }

        $this->assertSame($responses[0], $responses[1], 'An unknown address is told what a wrong password is.');
        $this->assertSame($responses[0], $responses[2], 'A person with no password is told the same.');
        $this->assertSame([1, 1, 1], $checks, 'Each answer checked one hash.');
        $this->assertSame(SignInFlows::WRONG, $responses[0]['body']['error']['message'] ?? null);
        $this->assertSame([], $this->openSessionsOf($known));
        $this->assertSame([], $this->openSessionsOf($withoutPassword));
    }
}
