<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use App\Http\Controllers\Public\Signing\SigningCodes;
use App\Services\Links\LinkTokens;
use Carbon\CarbonImmutable;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The base of the tests of the pages that sign the waiver on a person's own phone (docs/design.md AGR-6):
 * the frontend whole, with the API faked by answers shaped as the contract describes them, one request,
 * its agreement's text, and what a landing keeps for it.
 */
abstract class SigningTestCase extends PortalTestCase
{
    /** The code's secret, as the card's address carries it. */
    protected const string SECRET = 'aSigningCodeSecretNeverShownOfTwoHundredFiftySixBitsQrstuv';

    /** The emailed link's secret, as the server writes the link. */
    protected const string LINK_SECRET = 'aSigningLinkSecretOfAtLeastOneHundredTwentyEightBitsWxyz012';

    /** The token the link's secret is exchanged for. */
    protected const string LINK_TOKEN = 'theSigningLinksOwnToken';

    /** The request's id. */
    protected string $requestId;

    /** When the class's meeting starts. */
    protected CarbonImmutable $startsAt;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->requestId = A::id('signatureRequest');
        $this->startsAt = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
    }

    /**
     * The request as its read answers it to the code or the link.
     *
     * @param  string  $status  How it stands.
     * @param  string  $signer  Who signs: `person`, the person alone, or `guardian`, where a parent or guardian signs too.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    protected function request(string $status, string $signer = 'person', array $fields = []): array
    {
        return [
            'id' => $this->requestId, 'status' => $status, 'expiresAt' => CarbonImmutable::now('UTC')->addMinutes(10)->format('Y-m-d\TH:i:s\Z'),
            'agreement' => ['key' => 'waiver', 'versionNumber' => 2, 'name' => 'Sample waiver'],
            'forName' => 'Sample Person', 'stillToSign' => $signer === 'guardian' ? ['person', 'guardian'] : ['person'], 'signers' => $signer === 'guardian' ? ['person', 'guardian'] : ['person'],
            'event' => ['id' => A::id('event'), 'title' => 'Sample class', 'startsAt' => $this->startsAt->format('Y-m-d\TH:i:s\Z')],
            ...$fields,
        ];
    }

    /**
     * Script the request's read, for every call.
     *
     * @param  string  $status  How it stands.
     * @param  string  $signer  Who signs.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     */
    protected function scriptRequest(string $status, string $signer = 'person', array $fields = []): void
    {
        $this->api->fallback('GET', '/api/v1/signatureRequests/'.$this->requestId, 200, $this->request($status, $signer, $fields));
    }

    /**
     * Script the agreement's text, as anyone reads it.
     *
     * @param  int  $number  The version's number.
     * @param  string  $text  Its text.
     */
    protected function scriptText(int $number = 2, string $text = "First paragraph of the waiver.\n\nSecond paragraph of the waiver."): void
    {
        $this->api->fallback('GET', '/api/v1/agreements/waiver/versions/'.$number, 200, [
            'agreementKey' => 'waiver', 'number' => $number, 'text' => $text, 'takesEffectAt' => A::MOMENT, 'signAgainBy' => null, 'current' => true,
        ]);
    }

    /**
     * Keep the code for a request in this browser's session, as its landing keeps it.
     *
     * @param  ?string  $requestId  The request; this test's where null.
     */
    protected function holdCode(?string $requestId = null): void
    {
        $this->withSession([SigningCodes::SESSION => [($requestId ?? $this->requestId) => ['secret' => self::SECRET, 'expiresAt' => time() + 600]]]);
    }

    /**
     * Keep the link's token for a request in this browser's session, as its landing keeps it.
     *
     * @param  ?string  $requestId  The request; this test's where null.
     */
    protected function holdToken(?string $requestId = null): void
    {
        $requestId ??= $this->requestId;
        $this->withSession([LinkTokens::SESSION => ['signatureRequest '.$requestId => ['token' => self::LINK_TOKEN, 'type' => 'signatureRequest', 'recordId' => $requestId, 'expiresAt' => time() + 900]]]);
    }

    /**
     * The exchange's answer for a link.
     *
     * @param  string  $type  The link's type.
     * @return array<string, mixed>
     */
    protected function exchanged(string $type = 'signatureRequest'): array
    {
        return ['token' => self::LINK_TOKEN, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 900), 'type' => $type, 'recordId' => $this->requestId];
    }

    /**
     * A press of Sign, as the page's form sends it.
     *
     * @param  array<string, string>  $fields  Fields in place of the defaults.
     * @return array<string, string>
     */
    protected static function press(array $fields = []): array
    {
        return ['idempotencyKey' => str_repeat('c', 32), 'agreementKey' => 'waiver', 'versionNumber' => '2', 'agreed' => '1', 'nameAsSigned' => 'Sample Person', ...$fields];
    }
}
