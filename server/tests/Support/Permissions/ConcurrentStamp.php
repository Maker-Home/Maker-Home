<?php

declare(strict_types=1);

namespace Tests\Support\Permissions;

use App\Enums\Permissions\HoldingType;
use App\Services\Permissions\HoldingUses;
use App\Support\Permissions\HoldingRef;
use App\Support\PublicId;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

/**
 * A process of its own that stamps some holdings of one type of a person as used, outside any
 * transaction, for the test of the order a stamp takes its rows in: it boots the application afresh against
 * the run's database, stamps the holdings in the order given, and prints `done`.
 */
final class ConcurrentStamp
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  HoldingType  $type  The holdings' type.
     * @param  string  $personId  The person's public id.
     * @param  list<int>  $holdingKeys  The holdings' row keys, in the order they are given to the stamp.
     */
    public static function command(HoldingType $type, string $personId, array $holdingKeys): string
    {
        return 'require "vendor/autoload.php"; \\'.self::class.'::run('.var_export($type->value, true).', '.var_export($personId, true).', '.var_export(implode(',', $holdingKeys), true).');';
    }

    /**
     * Boot the application and stamp the holdings.
     *
     * @param  string  $type  The holdings' type, as its value.
     * @param  string  $personId  The person's public id.
     * @param  string  $holdingKeys  The holdings' row keys, comma separated, in the order given.
     *
     * @throws \RuntimeException When the person's id is not one.
     */
    public static function run(string $type, string $personId, string $holdingKeys): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $person = PublicId::fromText($personId);
        if (! $person instanceof PublicId) {
            throw new \RuntimeException('No person.');
        }
        $holdings = HoldingType::from($type);
        $refs = array_map(static fn (string $key): HoldingRef => $holdings === HoldingType::RoleGrant ? HoldingRef::roleGrant((int) $key) : HoldingRef::certificationHolding((int) $key), explode(',', $holdingKeys));
        $app->make(HoldingUses::class)->stamp($person, $refs);
        fwrite(STDOUT, 'done');
    }
}
