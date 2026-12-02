<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\ActorContext;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Registrations\SignatureRequestDelivery;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Registrations\SignatureRequest;
use App\Services\Hardware\HardwareService;
use App\Services\Registrations\PersonSignatureRequestsInclude;
use App\Services\Registrations\SignatureRequests;
use App\Support\ActedBy;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\FakeActorContext;
use Tests\Support\Hardware\DeviceKeys;

/**
 * The include `signatureRequests` of a person's read reads its page in the number of statements it
 * declares at most, whatever the number of requests, of the admins who made them, of the agreements they
 * ask and of the check-in tablets they were made at (docs/design.md API-25, MEM-22, HW-12): a page of one
 * request from one admin and a page of fifty from many admins over several agreements take the same
 * number, and a page with requests made at one tablet and at four, each in an area that requires an
 * agreement, take the same number, the most it declares.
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
        $this->assertLessThanOrEqual($include->statements(), $many, 'It runs no more than it states.');
        $statuses = $this->app->make(SignatureRequests::class)->statusesOf(array_values($this->stored(SignatureRequest::class)->where('person_id', $person->id)->orderBy('id')->get()->all()));
        $this->assertContains('open', array_map(static fn (object $status): string => $status->value, $statuses));
    }

    public function test_a_page_takes_its_declared_statements_whatever_the_tablets_it_was_made_at(): void
    {
        $include = $this->app->make(PersonSignatureRequestsInclude::class);
        $person = $this->people->withSignIn();
        $count = function () use ($include, $person): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $page = $include->page($person, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
            $statements = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertNotInstanceOf(Refusal::class, $page);

            return $statements;
        };
        [$holder] = $this->holding('Membership');
        $area = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), function (): Area {
            $fixture = $this->app->make(AreaFixture::class);
            $inside = $fixture->area('Shop', $fixture->area('Building'));
            $area = $this->stored(Area::class)->whereKey($inside->key)->firstOrFail();
            $this->app->make(SignedAgreementFixture::class)->requireOn($area, $this->agreement);

            return $area;
        });
        $this->requestFor($person, $this->agreement, $holder, SignatureRequestDelivery::Code);
        $this->atTablet($person, $this->tabletKey($area));
        // The first read asks once whether the hardware's pointing is on record yet, which the next reads remember.
        $count();
        $one = $count();

        for ($made = 0; $made < 3; $made++) {
            $this->atTablet($person, $this->tabletKey($area));
        }
        $four = $count();

        $this->assertSame($one, $four, 'More tablets take no statement more.');
        // Two of the statements it states are read only where a certification gives the permission, which other tests' records decide.
        $this->assertLessThanOrEqual($include->statements(), $four, 'It runs no more than it states.');
        $this->assertGreaterThanOrEqual($include->statements() - 2, $four, 'It states no more than it runs at most.');
    }

    /**
     * The key of a check-in tablet located in an area, added through the hardware's own service and set up
     * with its type's preset.
     *
     * @param  Area  $area  Where the tablet is.
     */
    private function tabletKey(Area $area): IntegrationKey
    {
        $adder = $this->people->person();
        $hardware = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), function () use ($adder, $area): Hardware {
            $added = $this->app->make(HardwareService::class)->add('Tablet '.bin2hex(random_bytes(3)), HardwareType::CheckInTablet, ActedBy::person($adder));
            $this->assertInstanceOf(Hardware::class, $added);
            $located = $this->app->make(HardwareService::class)->setLocation($added, $area);
            $this->assertInstanceOf(Hardware::class, $located);

            return $located;
        });

        return DeviceKeys::make($this->app, $hardware, $adder->publicId())->key;
    }

    /**
     * A request made for a person at a check-in tablet from a badge scanned there, stored as the tablet's press stores one.
     *
     * @param  Person  $person  Whom it is for.
     * @param  IntegrationKey  $key  The tablet's key.
     */
    private function atTablet(Person $person, IntegrationKey $key): void
    {
        DB::transaction(fn (): bool => (new SignatureRequest([
            'event_check_in_id' => null,
            'person_id' => $person->id,
            'document_id' => $this->agreement->id,
            'delivery' => SignatureRequestDelivery::Code,
            'made_by_person_id' => null,
            'made_by_integration_key_id' => $key->id,
            'secret_fingerprint' => SignatureRequests::fingerprint(bin2hex(random_bytes(16))),
            'sent_to_address' => null,
            'address_typed' => false,
            'sent_to_person_id' => null,
            'credential_type' => AccessCredentialType::Badge,
            'expires_at' => CarbonImmutable::now()->addMinutes(10),
        ]))->save());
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
