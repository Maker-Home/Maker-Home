<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\ApiClient;
use App\ApiClient\CourseDemand;
use App\ApiClient\PermissionKey;
use App\ApiClient\Setting;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\CurrentPerson;

/**
 * Whether a page of class demand draws the holders whose certification is due for renewal or expired
 * (docs/design.md CERT-8, EVT-20, REP-10): only while the setting that counts them as demand is on. A
 * person who may read the settings is answered by the setting itself (readSetting). For one who may
 * not, or where it cannot be read, the demand shown answers it: while the setting is off the server
 * counts none, so the column is drawn only where some course on the page counts one.
 */
final readonly class ExpiringDemand
{
    /** The setting that counts the expiring holders as demand. */
    public const string SETTING = 'classDemandCountsExpiring';

    /** What the column and the fact are headed. */
    public const string LABEL = 'Certifications expiring';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
    ) {}

    /**
     * Whether the expiring holders are drawn beside this demand.
     *
     * @param  list<?CourseDemand>  $demands  The demand the page shows, a course's null where it is not given.
     */
    public function shown(array $demands): bool
    {
        if ($this->access->holds(PermissionKey::SystemSettingView)) {
            try {
                $setting = $this->api->readSetting(self::SETTING);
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
