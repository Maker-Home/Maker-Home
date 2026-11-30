<?php

declare(strict_types=1);

namespace Tests\Support\Hardware;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Models\Events\Event;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Services\Hardware\HardwarePointing;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Settings\SettingsStore;
use App\Services\Tools\Tools;
use App\Support\ActedBy;
use App\Support\Hardware\HardwareSettings;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Refusal;
use App\Support\Settings\SettingView;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that acts on a piece of hardware, for the tests of two acts at once: two of these
 * run together against the run's database, each booting the application afresh, so their transactions
 * truly meet. Started as `php -r` with the run's environment; once booted it says `ready` on a line of
 * its own and waits at the gate, a session lock the test holds, then acts and prints what came of it:
 * `done` for a demonstration set or cleared, a piece pointed, retired or its key revoked, or plain HTTP turned on,
 * `key` for a key made tied to the piece, and the code of a refusal of a key, a move, a pointing or the
 * setting.
 */
final class ConcurrentHardwareAct
{
    /** Put the piece in a demonstration. */
    public const string DEMONSTRATE = 'demonstrate';

    /** Take the piece out of any demonstration. */
    public const string CLEAR = 'clear';

    /**
     * Make a key tied to the piece with its type's preset, the subject being the piece's id and the id of
     * the person who makes it with a colon between.
     */
    public const string MAKE_KEY = 'makeKey';

    /** Locate the piece at a tool, the subject being the piece's id and the tool's with a colon between. */
    public const string LOCATE = 'locate';

    /** Revoke the piece's working key through the keys' own revoke. */
    public const string REVOKE_KEY = 'revokeKey';

    /** Retire the piece through the hardware's own retire. */
    public const string RETIRE = 'retire';

    /** Turn on plain HTTP for legacy hardware, as an admin's write of the setting does (SEC-68). */
    public const string TURN_ON_PLAIN_HTTP = 'turnOnPlainHttp';

    /**
     * Point the piece at an event, the subject being the piece's id, the event's and the id of the person
     * who points it, with a colon between each.
     */
    public const string POINT = 'point';

    /**
     * The `php -r` code that starts one act.
     *
     * @param  string  $gate  The session lock to wait at before acting.
     * @param  string  $act  One of this class's acts.
     * @param  string  $subject  The piece's public id, with what the act names after it.
     */
    public static function command(string $gate, string $act, string $subject): string
    {
        return 'require "vendor/autoload.php"; \Tests\Support\Hardware\ConcurrentHardwareAct::run('.var_export($gate, true).', '.var_export($act, true).', '.var_export($subject, true).');';
    }

    /**
     * Boot the application, wait at the gate and act.
     *
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $act  One of this class's acts.
     * @param  string  $subject  The piece's public id; to make a key, the piece's id and the maker's with a
     *                           colon between; to locate it the piece's id and the tool's with a colon
     *                           between; or to point it the piece's id, the event's and the person's with a
     *                           colon between each.
     *
     * @throws \RuntimeException When the gate did not open within a minute, the piece is not on file, or
     *                           a demonstration's act was refused.
     */
    public static function run(string $gate, string $act, string $subject): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $hardware = $app->make(HardwareService::class);
        [$subject, $toolId, $personId] = [...explode(':', $subject, 3), '', ''];
        $piece = $hardware->find($subject);
        if (! $piece instanceof Hardware) {
            throw new \RuntimeException('The piece is not on file.');
        }
        $app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        if ($act === self::MAKE_KEY) {
            $preset = $piece->typeOf()->preset();
            $maker = (new Person)->newQuery()->where('public_id', $toolId)->first() ?? throw new \RuntimeException('The maker is not on file.');
            $made = $app->make(ConnectionInterface::class)->transaction(static fn (): MadeKey|Refusal => $app->make(IntegrationKeyService::class)->makeTied($piece, $piece->name, $preset->permissions, null, $preset->heartbeatIntervalSeconds, $maker->publicId(), null, $preset->allowedNetworks));
            fwrite(STDOUT, $made instanceof Refusal ? $made->code->value : 'key');

            return;
        }
        if ($act === self::POINT) {
            $event = (new Event)->newQuery()->where('public_id', $toolId)->first() ?? throw new \RuntimeException('The event is not on file.');
            $person = (new Person)->newQuery()->where('public_id', $personId)->first() ?? throw new \RuntimeException('The person is not on file.');
            $pointed = $app->make(HardwarePointing::class)->point($piece, $event, ActedBy::person($person));
            fwrite(STDOUT, $pointed instanceof Refusal ? $pointed->code->value : 'done');

            return;
        }
        if ($act === self::REVOKE_KEY) {
            $key = (new IntegrationKey)->newQuery()->where('hardware_id', $piece->id)->whereNull('revoked_at')->sole();
            $app->make(IntegrationKeyService::class)->revoke($key);
            fwrite(STDOUT, 'done');

            return;
        }
        if ($act === self::RETIRE) {
            $retired = $hardware->retire($piece);
            fwrite(STDOUT, $retired instanceof Refusal ? $retired->code->value : 'done');

            return;
        }
        if ($act === self::TURN_ON_PLAIN_HTTP) {
            $settings = $app->make(SettingsStore::class);
            $declaration = $settings->declared(HardwareSettings::PLAIN_HTTP_ENABLED) ?? throw new \RuntimeException('The setting is not declared.');
            $set = $app->make(ConnectionInterface::class)->transaction(static fn (): SettingView|Refusal => $settings->set($declaration, true));
            fwrite(STDOUT, $set instanceof Refusal ? $set->code->value : 'done');

            return;
        }
        if ($act === self::LOCATE) {
            $located = $app->make(ConnectionInterface::class)->transaction(static fn (): Hardware|Refusal => $hardware->setLocation($piece, $app->make(Tools::class)->inUseForUpdate($toolId) ?? throw new \RuntimeException('The tool is not on file.')));
            fwrite(STDOUT, $located instanceof Refusal ? $located->code->value : 'done');

            return;
        }
        $done = $act === self::CLEAR ? $hardware->clearDemonstration($piece) : $hardware->setDemonstration($piece, 'frontDoor', null);
        if (! $done instanceof Hardware) {
            throw new \RuntimeException('The act was refused.');
        }
        fwrite(STDOUT, 'done');
    }
}
