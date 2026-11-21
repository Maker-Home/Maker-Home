<?php

declare(strict_types=1);

namespace App\Services\Tours;

use App\ApiClient\ApiClient;
use App\ApiClient\AppData;
use App\ApiClient\ChangeAppDataRequest;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\CurrentPerson;
use App\Support\FrontendWiring;
use Illuminate\Container\Attributes\Scoped;
use Psr\Log\LoggerInterface;

/**
 * Which guided tours the signed-in person has taken, and whether they have done the practice class, as
 * this frontend keeps them in its app data for the person (docs/design.md POR-21, API-27):
 * `{"tours": {"<name>": <version>}, "practiceDone": true}`, and nothing else.
 *
 * It reads the app data once a request, the first time a tour's component asks (`readAppData`, with the
 * frontend's own client id), and never on a page that asks nothing. Nobody signed in, a refusal, a server
 * that is away and an answer that cannot be read are each "unknown" (null), and the page's script then
 * goes by the browser's own note. Its writes name one key each (`changeAppData`, a merge), so two tabs
 * that mark two tours do not undo each other. Nothing here decides what a person may do or see: the
 * object only says whether a tour is offered. One instance serves one request.
 */
#[Scoped]
final class ToursTaken
{
    /** The key of the object that holds the tours taken, by name, with the version taken. */
    public const string TOURS = 'tours';

    /** The key of the object that says the practice class was done. */
    public const string PRACTICE_DONE = 'practiceDone';

    /** Whether the app data has been read in this request. */
    private bool $read = false;

    /** The app data as read; null where it is unknown. */
    private ?\stdClass $data = null;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $person  Who is signed in.
     * @param  FrontendWiring  $wiring  The frontend's own client id.
     * @param  LoggerInterface  $log  Where an answer that cannot be read is told.
     */
    public function __construct(
        private readonly ApiClient $api,
        private readonly CurrentPerson $person,
        private readonly FrontendWiring $wiring,
        private readonly LoggerInterface $log,
    ) {}

    /**
     * The version of the tour of that name the person has taken.
     *
     * @param  string  $name  The tour's name.
     * @return ?int 0 where they have taken none; null where it is unknown.
     */
    public function version(string $name): ?int
    {
        $data = $this->data();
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
        $data = $this->data();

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

        return $this->change($patch);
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

        return $this->change($patch);
    }

    /**
     * The app data, read once a request.
     *
     * @return ?\stdClass Null where nobody is signed in, the read was refused, or its answer could not be read.
     */
    private function data(): ?\stdClass
    {
        if ($this->read) {
            return $this->data;
        }
        $this->read = true;
        $personId = $this->person->id();
        if ($personId === null) {
            return null;
        }
        try {
            $read = $this->api->readAppData($personId, $this->wiring->clientId());
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The tours taken could not be read', ['reason' => $failure->getMessage()]);

            return null;
        }
        $this->data = $read instanceof AppData ? $read->data : null;

        return $this->data;
    }

    /**
     * Send one merge of the app data.
     *
     * @param  \stdClass  $patch  The keys to set.
     * @return bool Whether the server kept it.
     */
    private function change(\stdClass $patch): bool
    {
        $personId = $this->person->id();
        if ($personId === null) {
            return false;
        }
        try {
            $changed = $this->api->changeAppData($personId, $this->wiring->clientId(), new ChangeAppDataRequest($patch));
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('A tour taken could not be kept', ['reason' => $failure->getMessage()]);

            return false;
        }

        return $changed instanceof AppData;
    }
}
