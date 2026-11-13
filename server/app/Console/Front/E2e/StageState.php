<?php

declare(strict_types=1);

namespace App\Console\Front\E2e;

/**
 * Where a browser stage stands, as its holder reports it to the front ({@see StageStatus}).
 */
enum StageState: string
{
    /** The holder is making the database and starting the servers. */
    case Starting = 'starting';

    /** The server, the frontend and the worker are up, and both servers answer. */
    case Ready = 'ready';

    /** The stage could not be built; the reason says why. The holder is taking down what it made. */
    case Failed = 'failed';

    /** Everything the stage made is gone: its processes, its database and its temp directory. */
    case Stopped = 'stopped';
}
