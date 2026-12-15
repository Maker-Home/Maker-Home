<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Demand;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\ProgramDemand;
use App\ApiClient\Setting;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\CurrentPerson;

/**
 * Whether a page of class demand draws the holders whose certification is due for renewal or expired
 * (docs/design.md CERT-8, EVT-20, REP-10): only while the setting that counts them as demand is on. A
 * person who may read the settings is answered by the setting itself (readSetting). For one who may
 * not, or where it cannot be read, the demand shown answers it: while the setting is off the server
 * counts none, so the column is drawn only where some program on the page counts one.
 */
final readonly class ExpiringDemand
{
    /** The setting that counts the expiring holders as demand. */
    public const string SETTING = 'demandCountsExpiring';

    /** What the column and the fact are headed. */
    public const string LABEL = 'Certifications expiring';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
    ) {}

    /**
     * The setting, added to the request's pool so a page sends it with its other reads, as {@see shown()}
     * reads it; null where the person may not read it.
     *
     * @return ?PendingCall<Setting>
     */
    public function ask(): ?PendingCall
    {
        return $this->access->mayCall('readSetting') ? $this->pool->readSetting(self::SETTING) : null;
    }

    /**
     * Whether the expiring holders are drawn beside this demand.
     *
     * @param  list<?ProgramDemand>  $demands  The demand the page shows, a program's null where it is not given.
     * @param  ?PendingCall<Setting>  $asked  The setting, asked ({@see ask()}); null to read it here.
     */
    public function shown(array $demands, ?PendingCall $asked = null): bool
    {
        if ($this->access->mayCall('readSetting')) {
            try {
                $setting = ($asked ?? $this->pool->readSetting(self::SETTING))->answer();
            } catch (UnexpectedAnswer) {
                $setting = null;
            }
            if ($setting instanceof Setting && is_bool($setting->value)) {
                return $setting->value;
            }
        }
        foreach ($demands as $demand) {
            if ($demand !== null && $demand->expiringCount > 0) {
                return true;
            }
        }

        return false;
    }
}
