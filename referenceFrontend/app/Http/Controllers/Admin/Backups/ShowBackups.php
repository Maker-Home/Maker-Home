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
 * `GET /admin/backups`: the system's status and the state of the backups (OPS-4, OPS-36).
 *
 * Whether the backup is stale is the API's to say, from its setting.
 */
final readonly class ShowBackups
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  OrganizationTime  $time  The organization's time zone.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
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
