<?php

declare(strict_types=1);

namespace Tests\Support\Areas;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\EventPlaceType;
use App\Models\Events\EventMeeting;
use App\Services\Areas\Areas;
use App\Services\Events\EventRepository;
use App\Services\Hardware\HardwareService;
use App\Services\Places\NamedPlaces;
use App\Services\Tools\Tools;
use App\Support\Api\PlainHttp;
use App\Support\Areas\AreaChange;
use App\Support\Events\EventAccess;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventSchedule;
use App\Support\Events\MeetingAreaInput;
use App\Support\Events\MeetingInput;
use App\Support\Refusal;
use App\Support\Tools\ToolChange;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Tests\Support\FakeActorContext;

/**
 * A process of its own for the tests of a tool, a piece of hardware or an area moved while the area it is
 * in is retired: it boots the application afresh against the run's database, so its transaction truly
 * meets the other's. Started as `php -r` with the run's environment, it does one act. `retire` retires an
 * area, moving what is inside it to another as the operation does; once it has listed what moves it says
 * `listed` on a line of its own and waits at the gate, a session lock the test holds, before it moves
 * anything. `moveTool`, `moveHardware` and `moveArea` say `ready` once booted, then move one tool, one
 * piece of hardware or one area to another area as changing a tool, setting a piece's location and
 * changing an area's parent do; `moveEvent` holds one event in another area, its meetings kept, as giving
 * an event its meetings and place does; `setEventAccess` gives one event an access that opens one area,
 * the area taken for update as it is read, as the places of an access sent are read
 * ({@see NamedPlaces::area()}). Each prints `done` or the code of its refusal.
 *
 * {@see Request()} instead makes one call of the API as a client does, through the whole of the HTTP
 * kernel, its transaction step and the step's runs again included, and prints its status, its refusal's
 * code and how many times its transaction was rolled back whole.
 */
final class ConcurrentAreaRetire
{
    /**
     * The `php -r` code that starts one process.
     *
     * @param  string  $act  `retire`, `moveTool`, `moveHardware`, `moveArea`, `moveEvent` or `setEventAccess`.
     * @param  string  $gate  The session lock a retiring waits at once it has listed what moves.
     * @param  string  $recordId  The area retired, or the tool, piece, area or event moved.
     * @param  string  $toId  The area that takes what is inside, or the new area of what is moved.
     */
    public static function command(string $act, string $gate, string $recordId, string $toId): string
    {
        return 'require "vendor/autoload.php"; \Tests\Support\Areas\ConcurrentAreaRetire::run('.var_export($act, true).', '.var_export($gate, true).', '.var_export($recordId, true).', '.var_export($toId, true).');';
    }

    /**
     * Boot the application and do the act.
     *
     * @param  string  $act  `retire`, `moveTool`, `moveHardware`, `moveArea`, `moveEvent` or `setEventAccess`.
     * @param  string  $gate  The session lock a retiring waits at.
     * @param  string  $recordId  The area retired, or the tool, piece, area or event moved.
     * @param  string  $toId  The area that takes what is inside, or the new area of what is moved.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or a record is not on file.
     */
    public static function run(string $act, string $gate, string $recordId, string $toId): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $areas = $app->make(Areas::class);
        $tools = $app->make(Tools::class);
        $hardware = $app->make(HardwareService::class);
        $app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $locks = $app->make(NamedLock::class);
        $connection = $app->make(ConnectionInterface::class);
        if ($act === 'moveTool') {
            $tool = $tools->record($recordId) ?? throw new \RuntimeException('The tool is not on file.');
            fwrite(STDOUT, "ready\n");
            fflush(STDOUT);
            $done = $connection->transaction(static function () use ($areas, $tools, $tool, $toId): object {
                $to = $areas->inUseForUpdate($toId) ?? throw new \RuntimeException('The area is not on file.');

                return $tools->change($tool, new ToolChange(null, true, $to));
            });
        } elseif ($act === 'moveHardware') {
            $piece = $hardware->find($recordId) ?? throw new \RuntimeException('The piece is not on file.');
            fwrite(STDOUT, "ready\n");
            fflush(STDOUT);
            $done = $connection->transaction(static function () use ($areas, $hardware, $piece, $toId): object {
                $to = $areas->inUseForUpdate($toId) ?? throw new \RuntimeException('The area is not on file.');

                return $hardware->setLocation($piece, $to);
            });
        } elseif ($act === 'moveEvent') {
            $events = $app->make(EventRepository::class);
            $event = $events->find($recordId) ?? throw new \RuntimeException('The event is not on file.');
            $kept = array_map(static fn (EventMeeting $meeting): MeetingInput => new MeetingInput($meeting->public_id, $meeting->starts_at->toDateTimeImmutable(), $meeting->ends_at->toDateTimeImmutable(), [new MeetingAreaInput($toId)]), $events->meetingsOf([$event])[$event->id] ?? []);
            fwrite(STDOUT, "ready\n");
            fflush(STDOUT);
            $done = $events->schedule($event, new EventSchedule($kept, new EventPlaceInput(EventPlaceType::Area), 'Moved.'));
        } elseif ($act === 'setEventAccess') {
            $events = $app->make(EventRepository::class);
            $event = $events->find($recordId) ?? throw new \RuntimeException('The event is not on file.');
            fwrite(STDOUT, "ready\n");
            fflush(STDOUT);
            $done = $connection->transaction(static function () use ($areas, $events, $event, $toId): object {
                $area = $areas->inUseForUpdate($toId);
                if ($area === null) {
                    return new Refusal(RefusalCode::UnknownReference, 'There is no such area.', 'No area that is not retired has that id.');
                }

                return $events->setAccess($event, new EventAccess([$area->id], [], 900, 900, false));
            });
        } elseif ($act === 'moveArea') {
            $moved = $areas->record($recordId) ?? throw new \RuntimeException('The area is not on file.');
            fwrite(STDOUT, "ready\n");
            fflush(STDOUT);
            $done = $connection->transaction(static function () use ($areas, $moved, $toId): object {
                $areas->lockTree();
                $to = $areas->inUseForUpdate($toId) ?? throw new \RuntimeException('The area is not on file.');

                return $areas->change($moved, new AreaChange(null, true, $to, false, null));
            });
        } else {
            $area = $areas->record($recordId) ?? throw new \RuntimeException('The area is not on file.');
            $waitAtGate = static function () use ($locks, $gate): ?Refusal {
                fwrite(STDOUT, "listed\n");
                fflush(STDOUT);
                if (! $locks->acquireForSession($gate, 60.0)) {
                    throw new \RuntimeException('The gate did not open.');
                }
                $locks->releaseForSession($gate);

                return null;
            };
            $done = $connection->transaction(static function () use ($areas, $area, $toId, $waitAtGate): object {
                $areas->lockTree();
                $moveTo = $areas->inUseForUpdate($toId) ?? throw new \RuntimeException('The area is not on file.');

                return $areas->retire($area, $moveTo, $waitAtGate);
            });
        }
        fwrite(STDOUT, $done instanceof Refusal ? $done->code->value : 'done');
    }

    /**
     * The `php -r` code that starts one process making one call of the API.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  array<string, string>  $headers  The headers, the credential and the version tag among them.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     */
    public static function requestCommand(string $method, string $uri, array $headers, ?array $body): string
    {
        return 'require "vendor/autoload.php"; \Tests\Support\Areas\ConcurrentAreaRetire::request('.var_export($method, true).', '.var_export($uri, true).', '.var_export($headers, true).', '.var_export($body, true).');';
    }

    /**
     * Boot the application, say `ready`, make the call through the HTTP kernel, and print its status, its
     * refusal's code (empty for none) and how many times its transaction was rolled back whole, each
     * apart by a space.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  array<string, string>  $headers  The headers.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     */
    public static function request(string $method, string $uri, array $headers, ?array $body): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $kernel = $app->make(HttpKernel::class);
        $kernel->bootstrap();
        $rolledBack = 0;
        $app->make(Dispatcher::class)->listen(TransactionRolledBack::class, static function (TransactionRolledBack $event) use (&$rolledBack): void {
            if ($event->connection->transactionLevel() === 0) {
                $rolledBack++;
            }
        });
        $server = ['MH_LISTENER' => PlainHttp::DIRECT_LISTENER];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $content = '';
        if ($body !== null) {
            $content = json_encode((object) $body, JSON_THROW_ON_ERROR);
            $server['CONTENT_TYPE'] = 'application/json';
        }
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        $request = Request::create('http://localhost'.$uri, $method, [], [], [], $server, $content);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $answer = json_decode((string) $response->getContent(), true);
        $code = is_array($answer) && is_array($answer['error'] ?? null) && is_string($answer['error']['code'] ?? null) ? $answer['error']['code'] : '';
        fwrite(STDOUT, $response->getStatusCode().' '.$code.' '.$rolledBack);
    }
}
