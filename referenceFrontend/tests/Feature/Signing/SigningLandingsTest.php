<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use App\Http\Controllers\Public\Signing\ShowSigningNotWorking;
use App\Http\Controllers\Public\Signing\SigningCodes;
use App\Services\Links\LinkTokens;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The two landings of the pages that sign a document (docs/design.md AGR-6, SEC-32), with the client's
 * answers scripted: a code open or signed already is kept and goes on to the request's page, whose
 * address holds no secret; a code ended, a wrong secret, or one over-long or missing goes to the page that
 * says it no longer works, keeping nothing; a link is exchanged and its token kept, and a link of another
 * type, or one the server refuses, goes to that page too. That page calls nothing.
 */
final class SigningLandingsTest extends SigningTestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function kept(): array
    {
        return ['open' => ['open'], 'signed' => ['signed']];
    }

    #[DataProvider('kept')]
    public function test_a_code_open_or_signed_is_kept_and_goes_on_to_the_requests_page(string $status): void
    {
        $this->scriptRequest($status);

        $this->get('/sign?request='.$this->requestId.'&secret='.self::SECRET)
            ->assertStatus(303)->assertRedirect('/sign/'.$this->requestId)->assertHeader('Referrer-Policy', 'no-referrer');

        $this->assertSame(['secret' => self::SECRET], $this->api->callsTo('GET', '/api/v1/signatureRequests/'.$this->requestId)[0]['query']);
        $this->assertSame(self::SECRET, session(SigningCodes::SESSION)[$this->requestId]['secret'] ?? null);
    }

    public function test_a_code_that_has_ended_is_said_at_its_address_to_no_longer_work(): void
    {
        $this->scriptRequest('ended');

        $this->get('/sign?request='.$this->requestId.'&secret='.self::SECRET)->assertOk()->assertSee('data-testid="signingNotWorking"', false);

        $this->assertNull(session(SigningCodes::SESSION));
    }

    public function test_a_wrong_secret_is_said_at_its_address_to_no_longer_work(): void
    {
        $this->api->respond('GET', '/api/v1/signatureRequests/'.$this->requestId, 404, A::refusal('notFound', 'There is no such signature request.'));

        $this->get('/sign?request='.$this->requestId.'&secret=aWrongSecret')->assertOk()->assertSee('data-testid="signingNotWorking"', false);

        $this->assertNull(session(SigningCodes::SESSION));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unread(): array
    {
        return [
            'an over-long secret' => ['?request={id}&secret='.str_repeat('a', 201)],
            'no secret' => ['?request={id}'],
            'an empty secret' => ['?request={id}&secret='],
            'no request' => ['?secret=aSecret'],
            'a request that is no id' => ['?request=not-an-id!&secret=aSecret'],
        ];
    }

    #[DataProvider('unread')]
    public function test_a_code_address_the_server_could_not_take_is_never_sent_and_says_so_where_it_stands(string $query): void
    {
        $this->get('/sign'.str_replace('{id}', $this->requestId, $query))->assertOk()->assertSee('data-testid="signingNotWorking"', false);

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/signatureRequests/'.$this->requestId));
    }

    public function test_a_link_is_exchanged_its_token_kept_and_goes_on_to_the_requests_page(): void
    {
        $this->api->respond('POST', '/api/v1/linkSessions', 201, $this->exchanged());

        $this->get('/sign/open?secret='.self::LINK_SECRET)
            ->assertStatus(303)->assertRedirect('/sign/'.$this->requestId)->assertHeader('Referrer-Policy', 'no-referrer');

        $this->assertSame(['secret' => self::LINK_SECRET], $this->api->callsTo('POST', '/api/v1/linkSessions')[0]['body']);
        $this->assertSame(self::LINK_TOKEN, session(LinkTokens::SESSION)['signatureRequest '.$this->requestId]['token'] ?? null);
    }

    public function test_a_link_of_another_type_is_said_at_its_address_to_no_longer_work_and_keeps_nothing(): void
    {
        $this->api->respond('POST', '/api/v1/linkSessions', 201, $this->exchanged('manageRegistration'));

        $this->get('/sign/open?secret='.self::LINK_SECRET)->assertOk()->assertSee('data-testid="signingNotWorking"', false);

        $this->assertNull(session(LinkTokens::SESSION));
    }

    public function test_a_refused_exchange_and_a_link_with_no_secret_are_said_at_their_address_to_no_longer_work(): void
    {
        $this->api->respond('POST', '/api/v1/linkSessions', 401, A::refusal('linkRefused', 'This link does not work any more.'));

        $this->get('/sign/open?secret='.self::LINK_SECRET)->assertOk()->assertSee('data-testid="signingNotWorking"', false);
        $this->get('/sign/open')->assertOk()->assertSee('data-testid="signingNotWorking"', false);
        $this->get('/sign/open?secret='.str_repeat('a', 201))->assertOk()->assertSee('data-testid="signingNotWorking"', false);

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/linkSessions'));
        $this->assertNull(session(LinkTokens::SESSION));
    }

    public function test_the_page_that_says_it_no_longer_works_says_what_to_do_and_calls_nothing(): void
    {
        $before = count($this->api->callsBesideTheOrganization());

        $this->get('/sign/open')->assertOk()
            ->assertSeeInOrder([ShowSigningNotWorking::TITLE, ShowSigningNotWorking::WHAT_TO_DO]);

        $this->assertCount($before, $this->api->callsBesideTheOrganization());
    }
}
