<?php

declare(strict_types=1);

namespace Tests\Unit\SecondFactorPages;

use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\FrontendSignIn\FrontendSignInState;
use App\Enums\SecondFactor\SecondFactorType;
use App\Models\People\Person;
use App\Support\Refusal;
use App\Support\SecondFactor\PasskeyCeremony;
use App\Support\SecondFactorPages\KeptInBrowser;
use App\Support\SecondFactorPages\StepOffer;
use App\Support\SecondFactorPages\StepOutcome;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;

/**
 * What a step after the first factor offers, and where it leaves a browser (docs/design.md SEC-2, R270):
 * an offer lists the person's ways and begins a passkey challenge only where a passkey is one of them,
 * keeping it under the step's name; an outcome is passed, wrong or ended, each with its address.
 */
final class StepOfferTest extends TestCase
{
    private Store $browser;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->browser = new Store('test', new ArraySessionHandler(10));
    }

    public function test_an_offer_without_a_passkey_begins_no_challenge_and_keeps_nothing(): void
    {
        $checks = $this->createMock(SecondFactorChecks::class);
        $checks->method('listFactors')->willReturn([SecondFactorType::AuthenticatorCode, SecondFactorType::RecoveryCode]);
        $checks->expects($this->never())->method('beginPasskeyCheck');

        $offer = StepOffer::make($checks, $this->browser, 'signIn', new Person);

        $this->assertSame(['authenticatorCode', 'recoveryCode'], $offer->wayValues());
        $this->assertNull($offer->passkeyOptions);
        $this->assertNull($offer->passkeyOptionsJson());
        $this->assertNull(KeptInBrowser::takeCeremony($this->browser, 'signIn'));
        $this->assertFalse($offer->elsewhere);
    }

    public function test_an_offer_says_where_the_persons_passkeys_all_belong_to_another_address(): void
    {
        $checks = $this->createStub(SecondFactorChecks::class);
        $checks->method('listFactors')->willReturn([SecondFactorType::RecoveryCode]);
        $checks->method('hasPasskeysElsewhere')->willReturn(true);

        $offer = StepOffer::make($checks, $this->browser, 'signIn', new Person);

        $this->assertSame(['recoveryCode'], $offer->wayValues());
        $this->assertNull($offer->passkeyOptions);
        $this->assertTrue($offer->elsewhere);
    }

    public function test_an_offer_with_a_passkey_keeps_its_challenge_under_the_steps_name_and_hands_the_browser_its_options(): void
    {
        $checks = $this->createStub(SecondFactorChecks::class);
        $checks->method('listFactors')->willReturn([SecondFactorType::PasskeyOrSecurityKey, SecondFactorType::RecoveryCode]);
        $checks->method('beginPasskeyCheck')->willReturn(new PasskeyCeremony('{"challenge":"kept"}', ['challenge' => 'for/the browser']));

        $offer = StepOffer::make($checks, $this->browser, 'link', new Person);

        $this->assertSame(['passkeyOrSecurityKey', 'recoveryCode'], $offer->wayValues());
        $this->assertSame('{"challenge":"for/the browser"}', $offer->passkeyOptionsJson());
        $this->assertNull(KeptInBrowser::takeCeremony($this->browser, 'signIn'), 'Another step\'s answer finds nothing.');
        $this->assertSame('{"challenge":"kept"}', KeptInBrowser::takeCeremony($this->browser, 'link'));
    }

    public function test_an_outcome_is_passed_wrong_or_ended_each_with_its_address(): void
    {
        $wrongAnswer = new Refusal(RefusalCode::InvalidArgument, 'That code is not right.', 'The code is not right.', ['code' => 'That code is not right.']);
        $ranOut = new Refusal(RefusalCode::SignInRanOut, 'That sign-in has run out.', 'It ran out.');

        $passed = StepOutcome::passed(FrontendSignInState::SignedIn, '/signIn/security');
        $wrong = StepOutcome::wrong($wrongAnswer, '/signIn/secondFactor');
        $ended = StepOutcome::ended($ranOut, '/signIn', 'That sign-in has run out.');

        $this->assertSame([FrontendSignInState::SignedIn, '/signIn/security', null, false, null], [$passed->state, $passed->address, $passed->refusal, $passed->answeredWrong, $passed->notice]);
        $this->assertSame([null, '/signIn/secondFactor', $wrongAnswer, true, null], [$wrong->state, $wrong->address, $wrong->refusal, $wrong->answeredWrong, $wrong->notice]);
        $this->assertSame([null, '/signIn', $ranOut, false, 'That sign-in has run out.'], [$ended->state, $ended->address, $ended->refusal, $ended->answeredWrong, $ended->notice]);
    }
}
