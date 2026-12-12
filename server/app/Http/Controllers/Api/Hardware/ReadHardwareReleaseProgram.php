<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Services\HardwareReleases\HardwareReleaseOrders;
use App\Services\HardwareReleases\HardwareReleases;
use App\Support\Api\Caller;
use App\Support\Contract\RespondsWithFileRange;
use App\Support\Files\StoredFileDownload;
use App\Support\HardwareReleases\ReleaseVersionInPath;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read the program of the release the calling hardware is ordered to run (docs/design.md HW-15), as
 * `application/octet-stream`. A reader reads it with its own key, beside its statement, and checks its size
 * and SHA-256 against the statement before it installs it.
 *
 * A download that was cut is taken up where it stopped: `Range: bytes=N-`, where byte N is inside the
 * program, is answered 206 with the bytes from N to the end and their `Content-Range`, and any other range,
 * or none, with the whole program and 200, as a server may ignore a range it does not take (RFC 9110,
 * section 14.2, https://www.rfc-editor.org/rfc/rfc9110.html). Either way the program is read and held to its
 * size and SHA-256 from its first byte, and an answer whose program is found damaged is cut off before its
 * last part.
 *
 * It is gated as the statement is: public, its own code refusing a call that brought no key, and answering
 * anything but the release the calling piece is ordered to run now as not found. It is never stored along
 * the way.
 */
#[RespondsWithFileRange]
final readonly class ReadHardwareReleaseProgram
{
    /** The one form of range taken: from a byte to the end. */
    private const string RANGE_PATTERN = '/\Abytes=([0-9]{1,18})-\z/';

    /**
     * @param  HardwareReleaseOrders  $orders  The order the calling piece keeps.
     * @param  HardwareReleases  $releases  Opens the program.
     */
    public function __construct(
        private HardwareReleaseOrders $orders,
        private HardwareReleases $releases,
    ) {}

    /**
     * The program, whole or from a byte.
     *
     * @param  Request  $request  The call, which carries the caller and any `Range`.
     * @param  ReleaseVersionInPath  $releaseVersion  The version the path names.
     * @return StoredFileDownload|Refusal A refusal with code `noCredential` for a call that brought no key,
     *                                    `notFound` for anything but the release the calling piece is ordered
     *                                    to run now, and `unavailable` when the plugin that keeps the program
     *                                    cannot give it now.
     */
    public function __invoke(Request $request, ReleaseVersionInPath $releaseVersion): StoredFileDownload|Refusal
    {
        $standing = $this->orders->standingFor(Caller::of($request), $releaseVersion);
        if ($standing instanceof Refusal) {
            return $standing;
        }
        $release = $standing[1];
        $program = $this->releases->openProgram($release);
        if ($program instanceof Refusal) {
            return $program;
        }
        $range = $request->headers->get('Range');
        $from = is_string($range) && preg_match(self::RANGE_PATTERN, $range, $match) === 1 && (int) $match[1] < $program->sizeBytes ? (int) $match[1] : null;

        return new StoredFileDownload($program, 'release-'.$release->version, from: $from);
    }
}
