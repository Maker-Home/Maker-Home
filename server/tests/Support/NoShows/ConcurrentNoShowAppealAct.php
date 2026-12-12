<?php

declare(strict_types=1);

namespace Tests\Support\NoShows;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRepository;
use App\Contracts\SettingsReader;
use App\Models\NoShows\NoShowAppeal;
use App\Models\Registrations\Registration;
use App\Services\NoShows\NoShowAppeals;
use App\Services\NoShows\NoShowExcuses;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that acts on one appealed no-show at the same moment as others, for the tests of
 * appeals sent together (docs/design.md EVT-22): several run together against the run's database, each
 * booting the application afresh, so their acts truly meet. Started as `php -r` with the run's
 * environment, it says `ready` on a line of its own and waits at the gate, a session lock the test holds;
 * then appeals the registration, declines its appeal, or excuses it as the admin named, and prints what
 * it did (`appealed`, `declined`, `excused`), or the refusal's code.
 */
final class ConcurrentNoShowAppealAct
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $act  `appeal`, `decline` or `excuse`.
     * @param  string  $registrationId  The public id of the registration, a no-show.
     * @param  string  $adminId  The public id of the admin who declines or excuses; any person for an appeal.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $act, string $registrationId, string $adminId, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.var_export($act, true).', '.var_export($registrationId, true).', '.var_export($adminId, true).', '.var_export($gate, true).');';
    }

    /**
     * Boot the application, wait at the gate and act.
     *
     * @param  string  $act  `appeal`, `decline` or `excuse`.
     * @param  string  $registrationId  The public id of the registration.
     * @param  string  $adminId  The public id of the admin.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, a record is not there, or the act is not one of the three.
     */
    public static function run(string $act, string $registrationId, string $adminId, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $admin = $app->make(PersonRepository::class)->find($adminId) ?? throw new \RuntimeException('The admin is not there.');
        $registration = (new Registration)->newQuery()->where('public_id', $registrationId)->first() ?? throw new \RuntimeException('The registration is not there.');
        $appeals = $app->make(NoShowAppeals::class);
        $excuses = $app->make(NoShowExcuses::class);

        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        [$done, $word] = match ($act) {
            'appeal' => [$appeals->appeal($registration, 'Called ahead.'), 'appealed'],
            'decline' => [$appeals->decline((new NoShowAppeal)->newQuery()->where('event_registration_id', $registration->id)->first() ?? throw new \RuntimeException('The appeal is not there.'), ActedBy::person($admin), 'Nothing backs it.'), 'declined'],
            'excuse' => [$excuses->excuse($registration, ActedBy::person($admin), 'Was in hospital that day.'), 'excused'],
            default => throw new \RuntimeException("No act {$act}."),
        };
        fwrite(STDOUT, $done instanceof Refusal ? $done->code->value : $word);
    }
}
