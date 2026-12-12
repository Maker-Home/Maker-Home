<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Backups;

use App\ApiClient\ApiPool;
use App\ApiClient\BackupStatus;
use App\ApiClient\Health;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/backups`: the system's status (readHealth, docs/design.md OPS-4) and the state of the
 * backups (readBackupStatus, OPS-36): the last good backup, when it was made, its size and where it
 * went, the last tested restore and whether it held, and whether the backup is stale, which the API
 * decides from its setting.
 */
final readonly class ShowBackups
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationTime  $time  The organization's time zone.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private OrganizationTime $time,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $this->access->token();
        $askedHealth = $this->pool->readHealth();
        $askedBackups = $this->pool->readBackupStatus();
        $health = $askedHealth->answer();
        $backups = $askedBackups->answer();
        $refused = $backups instanceof Refusal ? $this->refusals->forPerson($backups, 'readBackupStatus') : null;

        return new Response($this->views->make('admin.backups.index', [
            'health' => $health instanceof Health ? $health : null,
            'healthRefusal' => $health instanceof Refusal ? $this->refusals->forPerson($health, 'readHealth') : null,
            'backups' => $backups instanceof BackupStatus ? $backups : null,
            'backupsRefusal' => $refused,
            'zone' => $this->time->zone(),
        ])->render(), $refused === null ? 200 : AdminResponses::statusOf($refused));
    }
}
