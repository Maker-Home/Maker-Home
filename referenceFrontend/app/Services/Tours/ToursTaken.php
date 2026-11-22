<?php

declare(strict_types=1);

namespace App\Services\Tours;

use App\Services\AppData\FrontendAppData;
use Illuminate\Container\Attributes\Scoped;

/**
 * Which guided tours the signed-in person has taken, and whether they have done the practice class, as
 * this frontend keeps them in its app data for the person (docs/design.md POR-21, API-27):
 * `{"tours": {"<name>": <version>}, "practiceDone": true}`, beside the other keys the app data holds.
 *
 * It reads the app data through {@see FrontendAppData}, once a request, the first time a tour's component
 * asks, and never on a page that asks nothing. Nobody signed in, a refusal, a server that is away and an
 * answer that cannot be read are each "unknown" (null), and the page's script then goes by the browser's
 * own note. Its writes name one key each (a merge), so two tabs that mark two tours do not undo each
 * other. Nothing here decides what a person may do or see: the object only says whether a tour is
 * offered. One instance serves one request.
 */
#[Scoped]
final readonly class ToursTaken
{
    /** The key of the object that holds the tours taken, by name, with the version taken. */
    public const string TOURS = 'tours';

    /** The key of the object that says the practice class was done. */
    public const string PRACTICE_DONE = 'practiceDone';

    /**
     * @param  FrontendAppData  $appData  The frontend's app data for the person.
     */
    public function __construct(
        private FrontendAppData $appData,
    ) {}

    /**
     * The version of the tour of that name the person has taken.
     *
     * @param  string  $name  The tour's name.
     * @return ?int 0 where they have taken none; null where it is unknown.
     */
    public function version(string $name): ?int
    {
        $data = $this->appData->data();
        if ($data === null) {
            return null;
        }
        $tours = $data->{self::TOURS} ?? null;
        $version = $tours instanceof \stdClass ? ($tours->{$name} ?? null) : null;

        return is_int($version) && $version > 0 ? $version : 0;
    }

    /**
     * Whether the person has done the practice class.
     *
     * @return ?bool Null where it is unknown.
     */
    public function practiceDone(): ?bool
    {
        $data = $this->appData->data();

        return $data === null ? null : ($data->{self::PRACTICE_DONE} ?? null) === true;
    }

    /**
     * Keep that the person took the tour of that name at that version, naming that key alone.
     *
     * @param  string  $name  A tour's name the frontend declares.
     * @param  int  $version  The version taken, from 1.
     * @return bool Whether the server kept it.
     */
    public function keepTaken(string $name, int $version): bool
    {
        $tours = new \stdClass;
        $tours->{$name} = $version;
        $patch = new \stdClass;
        $patch->{self::TOURS} = $tours;

        return $this->appData->change($patch);
    }

    /**
     * Keep that the person has done the practice class, naming that key alone.
     *
     * @return bool Whether the server kept it.
     */
    public function keepPracticeDone(): bool
    {
        $patch = new \stdClass;
        $patch->{self::PRACTICE_DONE} = true;

        return $this->appData->change($patch);
    }
}
