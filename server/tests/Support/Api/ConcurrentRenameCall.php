<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\CallerIdentifier;
use App\Contracts\NamedLock;
use App\Contracts\PermissionAnswer;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Support\Api\Caller;
use App\Support\Api\PlainHttp;
use App\Support\PublicIdGenerator;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A process of its own that renames one thing of the audit tests through the whole HTTP kernel at the same
 * moment as a partner, for the test of a deadlock made on purpose (docs/design.md API-28): it boots the
 * application afresh against the run's database, registers the operation that exists only in the tests
 * ({@see RunAgainOperations}) with a caller who may use it, and holds its own session lock, which its try lets
 * go once it holds the path's thing and before it takes the second ({@see Operations\RunAgainScript::$holdsSecond}).
 * It says `ready` on a line of its own and waits at the gate, a session lock the test holds, then sends the call
 * and prints the status it was answered with, a space, how many times the operation's code ran, a space, and
 * the answer's body.
 */
final class ConcurrentRenameCall
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  array{thing: string, second: int, name: string, key: string, mine: string, partner: string, nested: bool, gate: string}  $call  The call, its locks, whether the second is held in a nested transaction, and the gate.
     */
    public static function command(array $call): string
    {
        return 'require "vendor/autoload.php"; \\'.self::class.'::run('.var_export(json_encode($call, JSON_THROW_ON_ERROR), true).');';
    }

    /**
     * Boot the application, wait at the gate and send the call.
     *
     * @param  string  $call  The call, as JSON.
     *
     * @throws \RuntimeException When the call is not given whole, or the gate did not open within a minute.
     */
    public static function run(string $call): void
    {
        $given = json_decode($call, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($given) || ! is_string($given['thing'] ?? null) || ! is_int($given['second'] ?? null) || ! is_string($given['name'] ?? null)
            || ! is_string($given['key'] ?? null) || ! is_string($given['mine'] ?? null) || ! is_string($given['partner'] ?? null) || ! is_string($given['gate'] ?? null)) {
            throw new \RuntimeException('No call.');
        }
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $callers = new ScriptedCallerIdentifier;
        $ids = $app->make(PublicIdGenerator::class);
        $callers->accept('memberToken', new Caller(CredentialType::Token, $ids->next(), $ids->next(), [TokenScope::Everything]));
        $app->instance(CallerIdentifier::class, $callers);
        $app->instance(PermissionAnswer::class, new EveryRecordPermissionAnswer(true));
        $app->instance(ReauthenticationVerifier::class, new ScriptedReauthentications);
        $script = RunAgainOperations::register($app);
        $script->holdsSecond = ['row' => $given['second'], 'mine' => $given['mine'], 'partner' => $given['partner'], 'nested' => ($given['nested'] ?? false) === true];
        DB::select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$given['mine']]);
        $request = Request::create(
            rtrim((string) $app->make('config')->get('app.url'), '/').RunAgainOperations::PATH.$given['thing'],
            'POST',
            [],
            [],
            [],
            ['MH_LISTENER' => PlainHttp::DIRECT_LISTENER, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer memberToken', 'HTTP_IDEMPOTENCY_KEY' => $given['key']],
            json_encode(['name' => $given['name']], JSON_THROW_ON_ERROR),
        );
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($given['gate'], 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($given['gate']);
        $response = $app->make(HttpKernel::class)->handle($request);
        DB::select('SELECT pg_advisory_unlock_all()');
        fwrite(STDOUT, $response->getStatusCode().' '.$script->runs.' '.(string) $response->getContent());
    }
}
