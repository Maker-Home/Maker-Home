<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Links;

use App\ApiClient\ExchangedLinkToken;
use App\ApiClient\SinglePurposeLinkType;
use App\Enums\SignInRefusal;
use App\Services\Links\LinkToken;
use App\Services\Links\LinkTokens;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;

/**
 * The tokens links were exchanged for (docs/design.md SEC-32; decision 57 of the phase 2 plan): kept by
 * their record and type, given only before they end, forgotten once done, the oldest let go past the most
 * one browser keeps; and a link's token as the transport sends it, never renewed.
 */
final class LinkTokensTest extends TestCase
{
    private const int NOW = 2000000000;

    private Store $session;

    private LinkTokens $tokens;

    #[\Override]
    protected function setUp(): void
    {
        $this->session = new Store('test', new ArraySessionHandler(10));
        $this->tokens = new LinkTokens($this->session);
    }

    /**
     * What an exchange answers.
     *
     * @param  string  $recordId  The record the link is for.
     * @param  int  $endsIn  How many seconds after now it ends.
     * @param  SinglePurposeLinkType  $type  The link's type.
     */
    private static function exchanged(string $recordId, int $endsIn = 600, SinglePurposeLinkType $type = SinglePurposeLinkType::PayOverdue): ExchangedLinkToken
    {
        return new ExchangedLinkToken('tokenOf'.$recordId, (new \DateTimeImmutable('@'.self::NOW))->modify('+'.$endsIn.' seconds'), $type, $recordId);
    }

    public function test_a_kept_token_is_given_for_its_record_and_type_until_it_ends(): void
    {
        $this->tokens->keep(self::exchanged('caseOne'));

        $this->assertSame('tokenOfcaseOne', $this->tokens->tokenFor('caseOne', 'payOverdue', self::NOW));
        $this->assertNull($this->tokens->tokenFor('caseOne', 'manageRegistration', self::NOW), 'Another type is not given it.');
        $this->assertNull($this->tokens->tokenFor('caseTwo', 'payOverdue', self::NOW));
        $this->assertNull($this->tokens->tokenFor('caseOne', 'payOverdue', self::NOW + 600), 'An ended token is not given.');
    }

    public function test_a_forgotten_token_is_not_given_and_the_oldest_goes_first(): void
    {
        for ($count = 0; $count <= LinkTokens::MOST; $count++) {
            $this->tokens->keep(self::exchanged('case'.$count));
        }
        $this->tokens->forget('case1', 'payOverdue');

        $this->assertNull($this->tokens->tokenFor('case0', 'payOverdue', self::NOW));
        $this->assertNull($this->tokens->tokenFor('case1', 'payOverdue', self::NOW));
        $this->assertSame('tokenOfcase2', $this->tokens->tokenFor('case2', 'payOverdue', self::NOW));
    }

    public function test_what_is_not_of_the_form_is_no_token(): void
    {
        $this->session->put(LinkTokens::SESSION, ['caseOne' => ['token' => 5, 'type' => 'payOverdue', 'expiresAt' => self::NOW + 9]]);

        $this->assertNull($this->tokens->tokenFor('caseOne', 'payOverdue', self::NOW));
    }

    public function test_two_links_of_one_record_are_each_kept_in_either_order(): void
    {
        foreach ([[SinglePurposeLinkType::ManageRegistration, SinglePurposeLinkType::ConfirmRegistrationAddress], [SinglePurposeLinkType::ConfirmRegistrationAddress, SinglePurposeLinkType::ManageRegistration]] as [$first, $second]) {
            $this->session->flush();
            $this->tokens->keep(new ExchangedLinkToken('first', (new \DateTimeImmutable('@'.self::NOW))->modify('+600 seconds'), $first, 'registrationOne'));
            $this->tokens->keep(new ExchangedLinkToken('second', (new \DateTimeImmutable('@'.self::NOW))->modify('+600 seconds'), $second, 'registrationOne'));

            $this->assertSame('first', $this->tokens->tokenFor('registrationOne', $first->value, self::NOW));
            $this->assertSame('second', $this->tokens->tokenFor('registrationOne', $second->value, self::NOW));
            $this->tokens->forget('registrationOne', $first->value);
            $this->assertNull($this->tokens->tokenFor('registrationOne', $first->value, self::NOW));
            $this->assertSame('second', $this->tokens->tokenFor('registrationOne', $second->value, self::NOW), 'Forgetting one keeps the other.');
        }
    }

    public function test_an_entry_kept_by_its_record_alone_is_no_token(): void
    {
        $this->session->put(LinkTokens::SESSION, ['caseOne' => ['token' => 'old', 'type' => 'payOverdue', 'expiresAt' => self::NOW + 9]]);

        $this->assertNull($this->tokens->tokenFor('caseOne', 'payOverdue', self::NOW));
    }

    public function test_a_links_token_is_sent_as_it_is_and_never_renewed(): void
    {
        $token = new LinkToken('aLinkToken');
        $token->refused();

        $this->assertSame('aLinkToken', $token->current());
        $this->assertSame('aLinkToken', $token->held());
        $this->assertSame(SignInRefusal::Refused, $token->notTaken());
        $this->assertNull((new LinkToken(null))->current());
        $this->assertNull((new LinkToken(null))->held());
    }
}
