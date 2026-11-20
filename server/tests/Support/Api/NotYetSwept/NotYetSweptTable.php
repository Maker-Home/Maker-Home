<?php

declare(strict_types=1);

namespace Tests\Support\Api\NotYetSwept;

use App\Http\Middleware\RequireIfMatch;
use Tests\Support\Api\RouteWalk;

/**
 * The writes that declare nothing yet of the record's version tag (docs/design.md API-26): one class in this
 * folder for each folder of controllers under `app/Http/Controllers/Api`, the operation's area, named as the
 * folder, whose `OPERATIONS` lists those of its writes that declare neither form of {@see RequireIfMatch},
 * each waiting for its area's sweep. The route walk ({@see RouteWalk::ifMatchFindings()}) passes a write
 * listed, and fails a row whose operation now declares one or is no longer served, so the table only shrinks.
 */
final class NotYetSweptTable
{
    /**
     * Every write listed, from every folder's class.
     *
     * @return array<string, string> The area each is listed under, by the operation's id.
     *
     * @throws \LogicException When a class of the folder lists no operations, or one is listed twice.
     */
    public static function operations(): array
    {
        $listed = [];
        foreach (glob(__DIR__.'/*.php') ?: [] as $file) {
            $area = basename($file, '.php');
            if ($area === 'NotYetSweptTable') {
                continue;
            }
            $operations = constant(__NAMESPACE__.'\\'.$area.'::OPERATIONS');
            if (! is_array($operations) || $operations === []) {
                throw new \LogicException("The writes not yet swept of {$area} list no operations: the file goes.");
            }
            foreach ($operations as $operationId) {
                if (isset($listed[(string) $operationId])) {
                    throw new \LogicException("The write {$operationId} is listed twice among the writes not yet swept.");
                }
                $listed[(string) $operationId] = $area;
            }
        }

        return $listed;
    }
}
