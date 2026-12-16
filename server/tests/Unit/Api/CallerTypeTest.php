<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\CallerType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Support\Api\Caller;
use App\Support\Api\VerifiedIntegrationKey;
use App\Support\PublicId;
use PHPUnit\Framework\TestCase;

/**
 * Who a caller is, decided once from what the identifying step holds (docs/design.md SEC-10): a person signed in
 * whose token reaches beyond one record, a general key alone, a frontend's key alone, which calls for a visitor,
 * and nobody for every other.
 */
final class CallerTypeTest extends TestCase
{
    public function test_a_token_that_signs_a_person_in_is_a_person_and_one_issued_for_one_record_is_nobody(): void
    {
        $this->assertSame(CallerType::Person, self::token(CredentialType::Token, [TokenScope::Everything])->type());
        $this->assertSame(CallerType::Person, self::token(CredentialType::PersonalToken, [TokenScope::EventsRead])->type(), 'A narrowed personal token signs its person in.');
        $this->assertSame(CallerType::Person, self::token(CredentialType::Token, [TokenScope::Everything], key: true)->type(), 'A frontend calling for a person speaks for that person.');
        $this->assertSame(CallerType::Nobody, self::token(CredentialType::PersonalToken, [TokenScope::PayLink])->type(), 'Every scope issued for one record signs nobody in.');
        $this->assertSame(CallerType::Nobody, self::token(CredentialType::Link, [TokenScope::PayLink])->type());
        $this->assertSame(CallerType::Nobody, self::token(CredentialType::HandOver, [TokenScope::HandOver])->type());
        $this->assertSame(CallerType::Nobody, Caller::nobody()->type());
    }

    public function test_a_key_alone_is_a_key_when_general_and_a_visitor_when_a_frontends_or_of_no_type_read(): void
    {
        $id = self::id('3');
        $general = new VerifiedIntegrationKey($id, IntegrationKeyType::of([Permission::EventsSessionView]));
        $frontend = new VerifiedIntegrationKey($id, IntegrationKeyType::of([Permission::SystemCallerAddressState]));

        $this->assertSame(CallerType::Key, $general->alone()->type());
        $this->assertSame(CallerType::Visitor, $frontend->alone()->type(), 'A frontend\'s key alone calls for a visitor, whether or not it states an address.');
        $this->assertSame(CallerType::Visitor, (new Caller(CredentialType::IntegrationKey, integrationKeyId: $id))->type(), 'A key whose type was not read is given least.');
    }

    /**
     * A caller that came with a token.
     *
     * @param  CredentialType  $credential  The token's type.
     * @param  list<TokenScope>  $scopes  Its scopes.
     * @param  bool  $key  Whether a key came beside it.
     */
    private static function token(CredentialType $credential, array $scopes, bool $key = false): Caller
    {
        return new Caller($credential, self::id('1'), self::id('2'), $scopes, $key ? self::id('3') : null);
    }

    /**
     * A fixed public id.
     *
     * @param  string  $seed  The one character it repeats.
     */
    private static function id(string $seed): PublicId
    {
        return PublicId::fromBytes(str_repeat($seed, 16));
    }
}
