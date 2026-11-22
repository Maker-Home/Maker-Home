<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Resources\Hardware\HardwareReleaseStatement;
use App\Services\HardwareReleases\HardwareReleaseOrders;
use App\Services\HardwareReleases\HardwareReleaseStatements;
use App\Support\Api\Caller;
use App\Support\HardwareReleases\ReleaseVersionInPath;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read the signed statement of the release the calling hardware is ordered to run (docs/design.md HW-15):
 * the release's version, its program's size and SHA-256, the version the order goes back from where it goes
 * back, and the server's Ed25519 signature over them, which the hardware checks against the public key
 * installed on it before it installs the program. A reader reads it with its own key once its state read
 * names a release.
 *
 * It takes no permission, and only a key tied to a piece of hardware reads anything by it, so it is public
 * and its own code refuses a call that brought no key. The key reads only the release its piece is ordered
 * to run, while that order stands, at the version exactly as the state read gave it: another piece's
 * release, another version, an order that ended and a deleted release are answered as not found, alike. A
 * retired piece's key is revoked as it is retired, so its call, as a revoked key's, is refused as one that
 * brought no key. The statement is made when asked, from the release and the order alone, reads nothing of
 * the request, and is never stored along the way.
 */
final readonly class ReadHardwareReleaseStatement
{
    /**
     * @param  HardwareReleaseOrders  $orders  The order the calling piece keeps.
     * @param  HardwareReleaseStatements  $statements  Makes and signs the statement.
     */
    public function __construct(
        private HardwareReleaseOrders $orders,
        private HardwareReleaseStatements $statements,
    ) {}

    /**
     * The statement.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  ReleaseVersionInPath  $releaseVersion  The version the path names.
     * @return HardwareReleaseStatement|Refusal A refusal with code `noCredential` for a call that brought no
     *                                          key, `notFound` for anything but the release the calling piece
     *                                          is ordered to run now, and `unavailable` where its type has no
     *                                          release key yet.
     */
    public function __invoke(Request $request, ReleaseVersionInPath $releaseVersion): HardwareReleaseStatement|Refusal
    {
        $standing = $this->orders->standingFor(Caller::of($request), $releaseVersion);
        if ($standing instanceof Refusal) {
            return $standing;
        }
        $statement = $this->statements->of($standing[1], $standing[0]);

        return $statement instanceof Refusal ? $statement : new HardwareReleaseStatement($statement);
    }
}
