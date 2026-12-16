<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Signing;

use App\ApiClient\SignatureRequest;
use App\Services\Admin\OrganizationTime;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;

/**
 * Where one signature request is signed, for the one signing page and its Sign
 * ({@see ShowSignatureRequest::draw()}, {@see SignSignatureRequest::sign()}): what the browser keeps for
 * it there, the organization's time the class's day is written in, read on that place's own client, the
 * page's address and its forms', where a request kept for nothing leads, the view the
 * page is drawn in with what that view draws beside the signing's own, and where the press that signs
 * the last part leads. The person's own phone is {@see self::phone()}; a check-in tablet draws the same
 * page in its own frame (App\Http\Controllers\Hardware\Tablet\ShowTabletSigning).
 */
final readonly class SigningPlace
{
    /** The view of the page on the person's own phone. */
    public const string PHONE_VIEW = 'public.signing.show';

    /**
     * @param  SigningKeeper  $keeper  What this browser keeps for the request here.
     * @param  OrganizationTime  $time  The organization's time zone, read on this place's own client.
     * @param  string  $page  The request's page.
     * @param  string  $sign  Where the page's forms send.
     * @param  ?string  $notWorking  Where a request this browser keeps nothing for leads; null to say on the
     *                               request's page itself that it no longer works.
     * @param  view-string  $view  The view the page is drawn in.
     * @param  array<string, mixed>  $values  What that view draws beside the signing's own.
     * @param  ?\Closure(SignatureRequest): RedirectResponse  $finished  Where the press that signs the last part leads, once the
     *                                                                   credential is forgotten; null to come back to the
     *                                                                   page, which says it is signed.
     */
    public function __construct(
        public SigningKeeper $keeper,
        public OrganizationTime $time,
        public string $page,
        public string $sign,
        public ?string $notWorking,
        public string $view = self::PHONE_VIEW,
        public array $values = [],
        public ?\Closure $finished = null,
    ) {}

    /**
     * The person's own phone: the page at /sign/{signatureRequestId}, read with what the phone keeps.
     *
     * @param  SigningCredentials  $credentials  What the phone keeps.
     * @param  OrganizationTime  $time  The organization's time zone, as this browser reads it.
     * @param  UrlGenerator  $urls  The signing pages' addresses.
     * @param  string  $signatureRequestId  The request.
     */
    public static function phone(SigningCredentials $credentials, OrganizationTime $time, UrlGenerator $urls, string $signatureRequestId): self
    {
        return new self(
            $credentials,
            $time,
            $urls->route('signing.show', ['signatureRequestId' => $signatureRequestId], false),
            $urls->route('signing.sign', ['signatureRequestId' => $signatureRequestId], false),
            null,
        );
    }
}
