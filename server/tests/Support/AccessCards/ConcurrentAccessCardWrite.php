<?php

declare(strict_types=1);

namespace Tests\Support\AccessCards;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Models\AccessCards\AccessCard;
use App\Models\People\Person;
use App\Services\AccessCards\AccessCards;
use App\Support\AccessCards\AccessCardNumber;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that makes one write about access cards at the same moment as others, for the
 * tests of writes sent together: several run together against the run's database, each booting the
 * application afresh, so their writes truly meet. Started as `php -r` with the run's environment; once
 * booted, and once it has read the records it names, it says `ready` on a line of its own and waits at the
 * gate, a session lock the test holds, then writes and prints its answer on one line.
 *
 * The writes, each with what it is given and what it prints:
 * - `assign` (person, number, and the id of the card it replaces or an empty text): assigns the card,
 *   and prints the card's public id, or the refusal's code.
 * - `unassign` (person, card): unassigns the person's card, and prints `unassigned`.
 */
final class ConcurrentAccessCardWrite
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $write  One of the writes above.
     * @param  list<string>  $values  What it is given, in the order above.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $write, array $values, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string|array $value): string => var_export($value, true), [$write, $values, $gate])).');';
    }

    /**
     * Boot the application, read what the write names, wait at the gate and write.
     *
     * @param  string  $write  One of the writes above.
     * @param  list<string>  $values  What it is given.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or a record named is not there.
     * @throws \LogicException When the write is not one of those above.
     */
    public static function run(string $write, array $values, string $gate): void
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
        $cards = $app->make(AccessCards::class);
        $person = self::person($values[0]);

        $act = match ($write) {
            'assign' => self::assigning($cards, $person, $values[1], $values[2]),
            'unassign' => self::unassigning($cards, $cards->ofPerson($person, $values[1]) ?? throw new \RuntimeException('No such card.')),
            default => throw new \LogicException("No such write: {$write}."),
        };

        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        fwrite(STDOUT, $act());
    }

    /**
     * Assign a card to a person, replacing one where it is named.
     *
     * @param  AccessCards  $cards  Assigns it.
     * @param  Person  $person  The person.
     * @param  string  $number  The number.
     * @param  string  $replacementFor  The id of the card it replaces; empty for none.
     * @return \Closure(): string The write, answering what it prints.
     *
     * @throws \RuntimeException When the number is not one.
     */
    private static function assigning(AccessCards $cards, Person $person, string $number, string $replacementFor): \Closure
    {
        $parsed = AccessCardNumber::parse($number) ?? throw new \RuntimeException('Not a number.');

        return static function () use ($cards, $person, $parsed, $replacementFor): string {
            $made = $cards->assign($person, $parsed, 'Sample card', $replacementFor === '' ? null : $replacementFor, ActedBy::system());

            return $made instanceof Refusal ? $made->code->value : $made->public_id;
        };
    }

    /**
     * Unassign a card.
     *
     * @param  AccessCards  $cards  Unassigns it.
     * @param  AccessCard  $card  The card, as read before the gate.
     * @return \Closure(): string The write, answering what it prints.
     */
    private static function unassigning(AccessCards $cards, AccessCard $card): \Closure
    {
        return static function () use ($cards, $card): string {
            $cards->unassign($card);

            return 'unassigned';
        };
    }

    /**
     * A person, by public id, as the write reads them before it waits.
     *
     * @param  string  $publicId  The id.
     *
     * @throws \RuntimeException When nobody has it.
     */
    private static function person(string $publicId): Person
    {
        return (new Person)->newQuery()->where('public_id', $publicId)->first() ?? throw new \RuntimeException('No such person.');
    }
}
