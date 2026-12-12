<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\Setting;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Roles\UnreadableResponse;
use App\Support\Api\ShownRefusal;
use Illuminate\Container\Attributes\Scoped;

/**
 * The two thresholds of points (docs/design.md VIO-1, VIO-4, OPS-9), the settings `violationSuspendAtPoints`
 * and `violationEndAtPoints`, read together (readSetting) where the person may read the settings: the Violation
 * types page's Thresholds card, its form, and the Tally of a person's Violations tab draw them. For a person
 * who may not read the settings nothing is asked, and each is drawn as not shown.
 *
 * It is bound for the request, and asking it twice asks once.
 */
#[Scoped]
final class ViolationThresholds
{
    /** The setting of the suspension threshold. */
    public const string SUSPEND = 'violationSuspendAtPoints';

    /** The setting of the ending threshold. */
    public const string END = 'violationEndAtPoints';

    /** @var ?PendingCall<Setting> The suspension threshold asked; null until it is, or where the person may not read it. */
    private ?PendingCall $suspend = null;

    /** @var ?PendingCall<Setting> The ending threshold asked; null until it is, or where the person may not read it. */
    private ?PendingCall $end = null;

    /** Whether the reads have been asked in this request. */
    private bool $asked = false;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  Whether the person may read the settings.
     * @param  RefusalsForPeople  $refusals  A refused read, as a person reads it.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly CurrentPerson $access,
        private readonly RefusalsForPeople $refusals,
    ) {}

    /**
     * Ask for both settings in the request's pool, once, where the person may read them.
     */
    public function ask(): void
    {
        if ($this->asked) {
            return;
        }
        $this->asked = true;
        if ($this->access->mayCall('readSetting')) {
            $this->suspend = $this->pool->readSetting(self::SUSPEND);
            $this->end = $this->pool->readSetting(self::END);
        }
    }

    /**
     * Whether the person may read the thresholds.
     */
    public function readable(): bool
    {
        $this->ask();

        return $this->suspend !== null;
    }

    /**
     * The suspension threshold's setting, its refusal fit to show, or null where it was not asked.
     */
    public function suspend(): Setting|ShownRefusal|null
    {
        $this->ask();

        return $this->getResult($this->suspend);
    }

    /**
     * The ending threshold's setting, its refusal fit to show, or null where it was not asked.
     */
    public function end(): Setting|ShownRefusal|null
    {
        $this->ask();

        return $this->getResult($this->end);
    }

    /**
     * A threshold's points, where its setting was given as a whole number; null otherwise.
     *
     * @param  Setting|ShownRefusal|null  $setting  The setting as read.
     */
    public static function points(Setting|ShownRefusal|null $setting): ?int
    {
        return $setting instanceof Setting && is_int($setting->value) ? $setting->value : null;
    }

    /**
     * One read's answer.
     *
     * @param  ?PendingCall<Setting>  $asked  The read asked; null where it was not.
     */
    private function getResult(?PendingCall $asked): Setting|ShownRefusal|null
    {
        if ($asked === null) {
            return null;
        }
        try {
            $result = $asked->answer();
        } catch (UnexpectedAnswer $failure) {
            $result = UnreadableResponse::of($failure);
        }

        return $result instanceof Refusal ? $this->refusals->forPerson($result, 'readSetting') : $result;
    }
}
