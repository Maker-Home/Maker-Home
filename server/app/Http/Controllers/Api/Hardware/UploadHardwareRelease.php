<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Hardware\UploadHardwareReleaseRequest;
use App\Http\Resources\Hardware\HardwareRelease;
use App\Services\HardwareReleases\HardwareReleaseResources;
use App\Services\HardwareReleases\HardwareReleases;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FileRefused;
use App\Support\HardwareReleases\ReleaseVersionInPath;
use App\Support\Refusal;

/**
 * Upload a release of a program for one type of hardware at one version (docs/design.md HW-15, SEC-17,
 * SEC-59): the program's bytes are the body of the call, and the type and the version are in the path. An
 * admin who manages all hardware presses Upload under Releases on the Hardware page, with a recent
 * reauthentication.
 *
 * The program is an ELF file of at most 25,000,000 bytes, its type read from its bytes. A type holds one
 * release at each version as the hardware orders versions, so 0.4 and 0.4.0 are one: a version on file is
 * refused, and a corrected program takes a new version. The same version and program sent again is answered
 * with the release on file, and nothing is written. Uploading is written to the audit trail; the program's
 * bytes are in no log line. An integration key given the permission uploads too, and the release records
 * the key as who uploaded it.
 */
final readonly class UploadHardwareRelease
{
    /**
     * @param  HardwareReleases  $releases  Keeps the release.
     * @param  HardwareReleaseResources  $resources  The release's answer.
     * @param  ActedByCaller  $actors  Who uploads it: the caller's person, or an integration key.
     */
    public function __construct(
        private HardwareReleases $releases,
        private HardwareReleaseResources $resources,
        private ActedByCaller $actors,
    ) {}

    /**
     * Upload it.
     *
     * @param  UploadHardwareReleaseRequest  $request  The program.
     * @param  HardwareType  $hardwareType  The type the path names.
     * @param  ReleaseVersionInPath  $releaseVersion  The version the path names.
     * @return HardwareRelease|Refusal A refusal with code `notFound` for a type that takes no releases,
     *                                 `invalidArgument` for a version on file for the type, `fileRefused` for a
     *                                 program that is not an ELF file, is too large or is empty,
     *                                 `requestTooLarge` for a body past what one request may carry, and
     *                                 `unavailable` when no storage plugin can take it now or fewer bytes
     *                                 arrived than the call stated.
     */
    public function __invoke(UploadHardwareReleaseRequest $request, HardwareType $hardwareType, ReleaseVersionInPath $releaseVersion): HardwareRelease|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        if ($hardwareType->releases() === null) {
            return StandardRefusals::notFound();
        }
        $sent = $request->sentFile(HardwareReleases::MAX_BYTES);
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $kept = $this->releases->add($hardwareType, $releaseVersion->version, $sent, $by);
        if ($kept instanceof FileRefused) {
            return new Refusal(RefusalCode::FileRefused, 'A release takes a program built for the hardware, up to 25 MB.', "The file was refused: {$kept->reason->value}.", ['file' => 'This file is not taken.']);
        }

        return $kept instanceof Refusal ? $kept : $this->resources->one($kept[0], $caller);
    }
}
