<?php

declare(strict_types=1);

namespace App\Services\HardwareReleases;

use App\Enums\Catalogue\RefusalCode;
use App\Models\Hardware\Hardware;
use App\Models\HardwareReleases\HardwareRelease;
use App\Support\Api\StandardRefusals;
use App\Support\HardwareReleases\ReleaseStatement;
use App\Support\HardwareReleases\ReleaseVersion;
use App\Support\Refusal;
use App\Support\Secrets\UnreadableSecret;

/**
 * The signed statement a piece of hardware checks before it runs the release it was ordered to run
 * (docs/design.md HW-15): made when it is asked for, from the release and the piece's order alone, and
 * stored nowhere. Its version is the release's as it was uploaded, its size and SHA-256 its program's as
 * the stored files recorded them, and its `backFrom` the order's, copied as it was written where
 * {@see ReleaseVersion::backFrom()} holds it to be one, and none otherwise, so a value kept that is not one
 * never stops the statement. It is signed
 * with the key of the release's type, over exactly the bytes the hardware checks
 * ({@see ReleaseStatement::body()}). Nothing of a request reaches it.
 */
final readonly class HardwareReleaseStatements
{
    /**
     * @param  HardwareReleases  $releases  Where a release's program is recorded.
     * @param  HardwareReleaseKeys  $keys  Signs with the type's key.
     */
    public function __construct(
        private HardwareReleases $releases,
        private HardwareReleaseKeys $keys,
    ) {}

    /**
     * The statement of the release a piece is ordered to run, signed.
     *
     * @param  HardwareRelease  $release  The release.
     * @param  Hardware  $piece  The piece, as read with its order.
     * @return string|Refusal The statement's bytes; a refusal with code `notFound` where the piece's order
     *                        names another release or none, the piece is of another type, or the program is
     *                        gone; `unavailable` where the type has no release key yet.
     *
     * @throws UnreadableSecret When the type's key does not decrypt with the keys this process holds.
     */
    public function of(HardwareRelease $release, Hardware $piece): string|Refusal
    {
        $type = $release->typeOf();
        $details = $type->releases();
        if ($piece->release_id !== $release->id || $piece->typeOf() !== $type || $details === null) {
            return StandardRefusals::notFound();
        }
        $program = $this->releases->programOf($release);
        if ($program === null || $program->sha256 === null) {
            return StandardRefusals::notFound();
        }
        $statement = new ReleaseStatement($details->statementFirstLine, $release->version, $program->size_bytes, $program->sha256, ReleaseVersion::backFrom($piece->release_back_from, $release->version));
        $signed = $this->keys->sign($type, $statement);
        if ($signed === null) {
            return new Refusal(RefusalCode::Unavailable, 'Updates can\'t be sent until the release key is made.', 'This type of hardware has no release key yet: mh hardware make-release-key makes it.');
        }

        return $signed;
    }
}
