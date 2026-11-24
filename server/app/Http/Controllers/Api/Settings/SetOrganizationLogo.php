<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Settings;

use App\Http\Controllers\Api\System\ReadOrganization;
use App\Http\Requests\Settings\SetOrganizationLogoRequest;
use App\Http\Resources\System\Organization;
use App\Services\System\OrganizationLogos;
use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * Set the organization's logo, in place of the one it had (docs/design.md OPS-9, SEC-17): every page's
 * header and the sign-in pages draw it in place of the name. Its type is read from its bytes, whatever it
 * is said to be, so an SVG is refused, and its width and height from its own header; it is kept as it was
 * sent. It has a new id each time, and the earlier logo is removed in the same change. The answer is the
 * organization as its read gives it, which names the new logo.
 */
final readonly class SetOrganizationLogo
{
    /**
     * @param  OrganizationLogos  $logos  Keeps the logo.
     * @param  ReadOrganization  $organization  The organization as its read gives it.
     */
    public function __construct(
        private OrganizationLogos $logos,
        private ReadOrganization $organization,
    ) {}

    /**
     * Set it.
     *
     * @param  SetOrganizationLogoRequest  $request  The logo.
     * @return Organization|Refusal A refusal with code `fileRefused` for a logo of a type not taken, too
     *                              large, too wide or tall, or empty; `requestTooLarge` for a body past
     *                              what one request may carry; `unavailable` when no file can be kept
     *                              now, when fewer bytes arrived than the call stated, or when another
     *                              change of the logo holds it too long.
     */
    public function __invoke(SetOrganizationLogoRequest $request): Organization|Refusal
    {
        $sent = $request->sentFile($this->logos->largestBytes());
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $kept = $this->logos->set($sent);
        if ($kept instanceof FileRefused) {
            return $kept->refusal();
        }

        return $kept instanceof Refusal ? $kept : ($this->organization)($request);
    }
}
