<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\Hardware;
use App\ApiClient\HardwareRelease;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\HardwareReads;
use App\Support\Admin\ReleaseVersions;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /admin/hardware/updates`: Update all, at the head of the Hardware page (docs/design.md HW-15):
 * "Update all readers", the same form as a piece's Update, offering only a release that some piece states
 * it runs, the highest version chosen, then Cancel and Update. It says which pieces are ordered and which
 * are left out ({@see UpdateAllHardware}). It is drawn from one read of the list, and carries, for each
 * piece Update all may order, its version tag and the version it states, which its order is held to. The
 * Hardware page opens it in a modal.
 */
final readonly class ShowUpdateAllHardware
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  HardwareReads  $reads  The releases and the pieces.
     * @param  AdminResponses  $responses  The page when a read is refused.
     * @param  ClockInterface  $clock  Now, for when each piece was last seen.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private HardwareReads $reads,
        private AdminResponses $responses,
        private ClockInterface $clock,
        private Factory $views,
    ) {}

    /**
     * The form.
     */
    public function __invoke(): Response
    {
        $this->access->token();
        $askedReleases = $this->reads->askReleases();
        $askedHardware = $this->reads->askHardware();
        $releases = $this->reads->releases(null, $askedReleases);
        if ($releases instanceof Refusal) {
            return $this->responses->refusedPage($releases, 'listHardwareReleases', 'Update all readers');
        }

        $read = $this->reads->hardware($askedHardware);
        if ($read instanceof Refusal) {
            return $this->responses->refusedPage($read, 'listHardware', 'Update all readers');
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());

        return new Response($this->views->make('admin.hardware.updateAll', [
            'pieces' => array_values(array_filter($read['items'], static fn (Hardware $piece): bool => UpdateAllHardware::seenLately($piece, $now))),
            'releases' => ReleaseVersions::newestFirst(array_values(array_filter($releases, static fn (HardwareRelease $release): bool => $release->inUse))),
            'hours' => UpdateAllHardware::SEEN_WITHIN_HOURS,
        ])->render());
    }
}
