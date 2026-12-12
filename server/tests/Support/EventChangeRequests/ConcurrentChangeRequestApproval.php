<?php

declare(strict_types=1);

namespace Tests\Support\EventChangeRequests;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRepository;
use App\Contracts\SettingsReader;
use App\Enums\EventChangeRequests\EventChangeRequestType;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Services\EventChangeRequests\EventChangeRequestReader;
use App\Services\EventChangeRequests\EventChangeRequests;
use App\Services\Events\EventRepository;
use App\Support\ActedBy;
use App\Support\EventChangeRequests\EventChangeRequestAsk;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own in which a person acts on a request to change a class at the same moment as
 * another, for the tests of things sent together: an admin approves it, declines it or cancels its class,
 * or its instructor withdraws it, or asks for its class to be canceled. Started as `php -r` with the run's
 * environment; once booted it says `ready` on a line of its own and waits at the gate, a session lock the
 * test holds, then acts and prints what was done (`approved`, `declined`, `withdrawn` or `canceled`; for an
 * ask, the state of the request made, `approved` where it was made at once and `pending` where it waits),
 * or the refusal's code. An exception
 * is left to end the process with its message, which the test reads as a failure.
 */
final class ConcurrentChangeRequestApproval
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $requestId  The public id of the request; empty for an ask.
     * @param  string  $adminId  The public id of the person who acts.
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $act  What they do: `approve`, `decline`, `withdraw`, `cancel` its class, or `ask` for it to be canceled.
     * @param  string  $eventId  The public id of its class, for a cancel and an ask; empty for any other act.
     */
    public static function command(string $requestId, string $adminId, string $gate, string $act = 'approve', string $eventId = ''): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$requestId, $adminId, $gate, $act, $eventId])).');';
    }

    /**
     * Boot the application, wait at the gate and act.
     *
     * @param  string  $requestId  The request's public id; empty for an ask.
     * @param  string  $adminId  The public id of the person who acts.
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $act  What they do: `approve`, `decline`, `withdraw`, `cancel` its class, or `ask` for it to be canceled.
     * @param  string  $eventId  The public id of its class, for a cancel and an ask; empty for any other act.
     *
     * @throws \RuntimeException When the gate did not open within a minute, an id names nothing, or the act is not one of these.
     */
    public static function run(string $requestId, string $adminId, string $gate, string $act = 'approve', string $eventId = ''): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $admin = $app->make(PersonRepository::class)->find($adminId) ?? throw new \RuntimeException('No such person.');
        $request = $act === 'ask' ? null : ($app->make(EventChangeRequestReader::class)->find($requestId) ?? throw new \RuntimeException('No such request.'));
        $event = $eventId === '' ? null : ($app->make(EventRepository::class)->find($eventId) ?? throw new \RuntimeException('No such class.'));
        $requests = $app->make(EventChangeRequests::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $answer = match ($act) {
            'approve' => $requests->approve($request ?? throw new \RuntimeException('No request.'), ActedBy::person($admin), false),
            'decline' => $requests->decline($request ?? throw new \RuntimeException('No request.'), ActedBy::person($admin), 'Another class holds the area then.'),
            'withdraw' => $requests->withdraw($request ?? throw new \RuntimeException('No request.'), $admin),
            'cancel' => $app->make(EventRepository::class)->cancel($event ?? throw new \RuntimeException('No class.'), 'The room flooded.'),
            'ask' => $requests->request($event ?? throw new \RuntimeException('No class.'), $admin, new EventChangeRequestAsk(EventChangeRequestType::Cancel, 'The room flooded.')),
            default => throw new \RuntimeException('No such act.'),
        };
        $done = $answer instanceof EventChangeRequest ? $answer->state->value : 'canceled';
        fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : $done);
    }
}
