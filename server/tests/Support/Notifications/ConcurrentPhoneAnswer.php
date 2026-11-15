<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRecords;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\CredentialKind;
use App\Services\Notifications\PhoneConfirmations;
use App\Support\Api\RefusalResponse;
use App\Support\Audit\Actor;
use App\Support\Refusal;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

/**
 * A process of its own that answers the code texted to a person's phone number, for the test of two
 * right answers at once: two of these run together against the run's database, each booting the
 * application afresh, so their writes truly meet. Started as `php -r` with the run's environment; once
 * booted it says `ready` on a line of its own and waits at the gate, a session lock the test holds, then
 * answers and prints what came of it: `confirmed`, `asked` or the refusal's code.
 */
final class ConcurrentPhoneAnswer
{
    /**
     * The `php -r` code that starts one answer.
     *
     * @param  string  $gate  The session lock to wait at before answering.
     * @param  string  $personId  The person's public id.
     * @param  string  $code  The code to answer.
     * @param  string  $address  The address the answer comes from.
     */
    public static function command(string $gate, string $personId, string $code, string $address): string
    {
        return 'require "vendor/autoload.php"; \Tests\Support\Notifications\ConcurrentPhoneAnswer::run('
            .implode(', ', array_map(static fn (string $argument): string => var_export($argument, true), [$gate, $personId, $code, $address])).');';
    }

    /**
     * Boot the application, wait at the gate and answer.
     *
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $personId  The person's public id.
     * @param  string  $code  The code to answer.
     * @param  string  $address  The address the answer comes from.
     *
     * @throws \RuntimeException When the person is not found, or the gate did not open within a minute.
     */
    public static function run(string $gate, string $personId, string $code, string $address): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $person = $app->make(PersonRecords::class)->find($personId);
        if ($person === null) {
            throw new \RuntimeException('The person is not there.');
        }
        $confirmations = $app->make(PhoneConfirmations::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        $actor = new Actor(origin: ActorOrigin::Job, kind: ActorKind::System, credentialKind: CredentialKind::None, requestId: null, cause: 'test:twoPhoneAnswersAtOnce');
        $answer = $app->make(ActorContext::class)->actingAs($actor, static fn (): mixed => $confirmations->answer($person, $code, $address));
        fwrite(STDOUT, match (true) {
            $answer instanceof Refusal => $answer->code->value,
            $answer instanceof RefusalResponse => $answer->refusal->code->value,
            default => $answer->confirmed ? 'confirmed' : 'asked',
        });
    }
}
