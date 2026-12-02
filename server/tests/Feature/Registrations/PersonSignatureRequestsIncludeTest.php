<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Registrations\SignatureRequestDelivery;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Models\Registrations\SignatureRequest;
use App\Services\Registrations\PersonSignatureRequestsInclude;
use App\Services\Registrations\SignatureRequests;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Agreements\TestAgreements;

/**
 * The include `signatureRequests` of a person's read reads its page in the number of statements it
 * declares, whatever the number of requests, of the admins who made them and of the agreements they ask
 * (docs/design.md API-25, MEM-22): a page of one request from one admin, and a page of fifty from many
 * admins over several agreements, each take that number.
 */
final class PersonSignatureRequestsIncludeTest extends PersonSignatureRequestsTestCase
{
    public function test_a_page_takes_its_declared_statements_whatever_the_makers_and_agreements(): void
    {
        $include = $this->app->make(PersonSignatureRequestsInclude::class);
        $person = $this->people->withSignIn();
        [$holder] = $this->holding('Membership');
        $count = function () use ($include, $person): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $page = $include->page($person, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
            $statements = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertNotInstanceOf(Refusal::class, $page);

            return $statements;
        };
        $this->requestFor($person, $this->agreement, $holder, SignatureRequestDelivery::Code);
        $few = $count();

        $agreements = [$this->agreement];
        for ($made = 0; $made < 4; $made++) {
            $agreement = DB::transaction(fn (): Document => $this->app->make(TestAgreements::class)->create('Agreement '.$made, 'The text.', false, null));
            $this->assertInstanceOf(Document::class, $agreement);
            $agreements[] = $agreement;
        }
        $makers = [$holder];
        for ($made = 0; $made < 9; $made++) {
            $makers[] = $made % 3 === 0 ? $this->holding('Membership')[0] : $this->people->person();
        }
        for ($made = 1; $made < 50; $made++) {
            $this->requestFor($person, $agreements[$made % 5], $makers[$made % 10], $made % 2 === 0 ? SignatureRequestDelivery::Code : SignatureRequestDelivery::Email);
        }
        $many = $count();

        $this->assertSame(50, $this->stored(SignatureRequest::class)->where('person_id', $person->id)->count());
        $this->assertSame($few, $many, 'More requests, makers and agreements take no statement more.');
        // Two of the statements it states are read only where a certification gives the permission, which other tests' records decide.
        $this->assertLessThanOrEqual($include->statements(), $many, 'It runs no more than it states.');
        $this->assertGreaterThanOrEqual($include->statements() - 2, $many, 'It states no more than it runs at most.');
        $statuses = $this->app->make(SignatureRequests::class)->statusesOf(array_values($this->stored(SignatureRequest::class)->where('person_id', $person->id)->orderBy('id')->get()->all()));
        $this->assertContains('open', array_map(static fn (object $status): string => $status->value, $statuses));
    }

    /**
     * A request made for a person, stored as the press stores one.
     *
     * @param  Person  $person  Whom it is for.
     * @param  Document  $agreement  What it asks.
     * @param  Person  $by  Who made it.
     * @param  SignatureRequestDelivery  $delivery  How it reaches them.
     */
    private function requestFor(Person $person, Document $agreement, Person $by, SignatureRequestDelivery $delivery): void
    {
        $code = $delivery === SignatureRequestDelivery::Code;
        $address = $code ? null : $this->addressOf($person);
        DB::transaction(static fn (): bool => (new SignatureRequest([
            'event_check_in_id' => null,
            'person_id' => $person->id,
            'document_id' => $agreement->id,
            'delivery' => $delivery,
            'made_by_person_id' => $by->id,
            'secret_fingerprint' => $code ? SignatureRequests::fingerprint(bin2hex(random_bytes(16))) : null,
            'sent_to_address' => $address,
            'address_typed' => false,
            'sent_to_person_id' => $code ? null : $person->id,
            'expires_at' => CarbonImmutable::now()->addMinutes(10),
        ]))->save());
    }
}
