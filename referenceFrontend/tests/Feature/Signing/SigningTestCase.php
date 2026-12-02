<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use App\Http\Controllers\Public\Signing\SigningCodes;
use App\Services\Links\LinkTokens;
use Carbon\CarbonImmutable;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The base of the tests of the pages that sign a document on a person's own phone (docs/design.md AGR-6):
 * the frontend whole, with the API faked by answers shaped as the contract describes them, one request,
 * which gives the version it asks with that version's text, and what a landing keeps for it.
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
            'id' => $this->requestId,
            'etag' => '"r8e147c6bc5b4703c3e51e1073a86d398"', 'status' => $status, 'expiresAt' => CarbonImmutable::now('UTC')->addMinutes(10)->format('Y-m-d\TH:i:s\Z'),
            'agreement' => ['documentId' => 'agreementxxxxxxxxxxxxx', 'versionNumber' => 2, 'title' => 'Sample agreement', 'body' => "First paragraph of the agreement.\n\nSecond paragraph of the agreement.", 'bodyFormat' => 'plain', 'pdf' => null, 'files' => []],
            'place' => null, 'forName' => 'Sample Person', 'stillToSign' => $signer === 'guardian' ? ['person', 'guardian'] : ['person'], 'signers' => $signer === 'guardian' ? ['person', 'guardian'] : ['person'],
            'event' => ['id' => A::id('event'), 'etag' => '"rf05e3a839b88131aa2641952239dbef1"', 'title' => 'Sample class', 'startsAt' => $this->startsAt->format('Y-m-d\TH:i:s\Z'), 'toSign' => []],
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
        return ['idempotencyKey' => str_repeat('c', 32), 'documentId' => 'agreementxxxxxxxxxxxxx', 'versionNumber' => '2', 'agreed' => '1', 'nameAsSigned' => 'Sample Person', ...$fields];
    }
}
