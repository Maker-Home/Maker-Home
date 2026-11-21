<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Contracts\People\PersonRecords;
use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\Seams\SinglePurposeLinkTypes;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;

/**
 * The public quotePrice with a single-purpose link's token (docs/design.md SEC-32, API-24, PAY-70): a
 * link never signs its person in to anything else, so its token is priced as no caller at all, and a code
 * made for that person is refused as it is to anyone, while their own sign-in is priced as them.
 */
final class QuotePriceWithLinkTokenTest extends PricingTestCase
{
    public function test_a_links_token_is_priced_as_no_caller_and_not_as_its_person(): void
    {
        $plan = $this->fixture->plan();
        [$member, $as] = $this->signedIn();
        $code = $this->pricing->shareCode(forPersonId: $member->public_id);
        $body = ['type' => 'membershipTerm', 'thingId' => $plan->public_id, 'code' => $code->code];
        $people = $this->app->make(PersonRecords::class);
        // The recovery part registers its own cases at boot; the test's stand-in, a case that is its person, takes their place.
        $this->app->instance(LinkSubjects::class, new LinkSubjects);
        $this->app->instance(SinglePurposeLinkTypes::class, new SinglePurposeLinkTypes);
        $this->app->forgetInstance(SinglePurposeLinkService::class);
        $this->app->forgetInstance(SinglePurposeLinks::class);
        $this->app->make(LinkSubjects::class)->add(SinglePurposeLinkSubject::RecoveryCase, static fn (string $id): ?LinkSubject => ($person = $people->find($id)) === null ? null : new LinkSubject($person, $person));
        $this->app->make(SinglePurposeLinkTypes::class)->own(SinglePurposeLinkType::PayOverdue, static fn (string $id): bool => true);
        $secret = $this->app->make(SinglePurposeLinks::class)->issue(SinglePurposeLinkType::PayOverdue, $member->public_id);
        $this->assertIsString($secret);
        $link = ['Authorization' => 'Bearer '.$this->callOperationFromRead('POST', '/api/v1/linkExchanges', ['secret' => $secret])->assertStatus(201)->json('token')];

        $this->callOperationFromRead('POST', '/api/v1/priceQuotes', $body, $link)->assertStatus(422)->assertJsonPath('error.code', 'codeRefused');
        $this->callOperationFromRead('POST', '/api/v1/priceQuotes', $body, $as)->assertStatus(200)->assertJsonPath('lines.0.beforeTax.amount', 1875);
    }
}
