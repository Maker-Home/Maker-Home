<?php

declare(strict_types=1);

namespace App\Console\Commands\Lint;

use App\Console\Front\KeptAudits;
use Illuminate\Contracts\Foundation\Application;
use Psr\Clock\ClockInterface;

/**
 * The reports of the check of the dependencies kept for a day, as `mh lint` reads them: those the front
 * keeps beside them, under the checkout that holds the server's folder ({@see KeptAudits}).
 */
final readonly class KeptReports
{
    /** The kept reports. */
    public KeptAudits $audits;

    /**
     * The kept reports under the checkout's root, the one that holds the server's folder unless another is given.
     *
     * @param  ClockInterface  $clock  When it is now, against which a report's age is read.
     * @param  ?string  $root  Another folder to take as the checkout's root; null for the one that holds the server's.
     */
    public function __construct(Application $app, ClockInterface $clock, ?string $root = null)
    {
        $this->audits = new KeptAudits($root ?? dirname($app->basePath()), $clock);
    }
}
