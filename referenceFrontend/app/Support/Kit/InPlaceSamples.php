<?php

declare(strict_types=1);

namespace App\Support\Kit;

use Illuminate\Contracts\Session\Session;

/**
 * What the kit's page of parts that act in place shows (/components/inPlace): thirty sample people, who
 * is checked in among them, a sample note, how many guests come, three sample files and how many times
 * the press whose answer can be lost was sent, how many times the route that answers with a fault was
 * reached, which of the two routes of one form was sent to last, whether the sample is started and
 * whether its code is shown, and how many times Count was pressed. It is kept in the browser's session under one key, so a
 * press shows its change on the page it redraws; none of it is a record, and nothing reaches the API.
 * The kit's pages are served in development and testing alone (routes/web/kit.php).
 */
final readonly class InPlaceSamples
{
    /** The session's key for what the samples hold. */
    public const string KEY = 'kit.inPlace';

    /** How many sample people the long list holds. */
    public const int PEOPLE = 30;

    /** The most guests the sample sheet allows. */
    public const int MOST_GUESTS = 5;

    /** The sample files, by their place in the list. */
    public const array FILES = ['The plan of the room', 'The price list', 'The opening hours'];

    /** What the samples hold before anything is pressed. */
    private const array START = ['here' => [2, 5], 'note' => 'Bring safety glasses.', 'guests' => 3, 'files' => [0, 1, 2], 'sent' => 0, 'reached' => 0, 'routed' => '', 'started' => false, 'code' => false, 'counted' => 0];

    /**
     * @param  Session  $session  The browser's session.
     */
    public function __construct(private Session $session) {}

    /**
     * A sample person's name, by their number from 1.
     *
     * @param  int  $number  The number.
     */
    public static function name(int $number): string
    {
        return 'Sample Person '.$number;
    }

    /**
     * The numbers of the sample people who are checked in, from the lowest.
     *
     * @return list<int>
     */
    public function here(): array
    {
        $here = $this->held()['here'];
        sort($here);

        return $here;
    }

    /**
     * Check a sample person in, or take the check-in back where they are checked in.
     *
     * @param  int  $number  The person's number, from 1.
     * @return bool Whether they are checked in now.
     */
    public function toggle(int $number): bool
    {
        $held = $this->held();
        $in = ! in_array($number, $held['here'], true);
        $held['here'] = $in ? [...$held['here'], $number] : array_values(array_diff($held['here'], [$number]));
        $this->keep($held);

        return $in;
    }

    /**
     * The sample note.
     */
    public function note(): string
    {
        return $this->held()['note'];
    }

    /**
     * Change the sample note.
     *
     * @param  string  $note  The note.
     */
    public function setNote(string $note): void
    {
        $this->keep(['note' => $note] + $this->held());
    }

    /**
     * How many guests come.
     */
    public function guests(): int
    {
        return $this->held()['guests'];
    }

    /**
     * One guest more or one fewer, within none and {@see MOST_GUESTS}.
     *
     * @param  int  $by  One or minus one.
     * @return bool Whether the count changed; false at its edge.
     */
    public function changeGuests(int $by): bool
    {
        $held = $this->held();
        $guests = $held['guests'] + $by;
        if ($guests < 0 || $guests > self::MOST_GUESTS) {
            return false;
        }
        $this->keep(['guests' => $guests] + $held);

        return true;
    }

    /**
     * The sample files still listed, by their place in {@see FILES}.
     *
     * @return array<int, string>
     */
    public function files(): array
    {
        return array_intersect_key(self::FILES, array_flip($this->held()['files']));
    }

    /**
     * Take a sample file off the list.
     *
     * @param  int  $file  Its place in {@see FILES}.
     * @return ?string Its name; null where it is not listed.
     */
    public function delete(int $file): ?string
    {
        $held = $this->held();
        if (! in_array($file, $held['files'], true)) {
            return null;
        }
        $this->keep(['files' => array_values(array_diff($held['files'], [$file]))] + $held);

        return self::FILES[$file];
    }

    /**
     * List every sample file again.
     */
    public function putBack(): void
    {
        $this->keep(['files' => array_keys(self::FILES)] + $this->held());
    }

    /**
     * How many times the press whose answer can be lost was sent.
     */
    public function sent(): int
    {
        return $this->held()['sent'];
    }

    /**
     * Count one more sending of the press whose answer can be lost.
     */
    public function send(): void
    {
        $held = $this->held();
        $this->keep(['sent' => $held['sent'] + 1] + $held);
    }

    /**
     * How many times Count, the press beside the part that reads every second, was pressed.
     */
    public function counted(): int
    {
        return $this->held()['counted'];
    }

    /**
     * Count one more press of Count.
     *
     * @return int How many times it has been pressed now.
     */
    public function count(): int
    {
        $held = $this->held();
        $this->keep(['counted' => $held['counted'] + 1] + $held);

        return $held['counted'] + 1;
    }

    /**
     * How many times the route that answers with a fault was reached.
     */
    public function reached(): int
    {
        return $this->held()['reached'];
    }

    /**
     * Count one more reach of the route that answers with a fault.
     */
    public function reach(): void
    {
        $held = $this->held();
        $this->keep(['reached' => $held['reached'] + 1] + $held);
    }

    /**
     * Which of the two routes of one form was sent to last: `first`, `second`, or empty for neither.
     */
    public function routed(): string
    {
        return $this->held()['routed'];
    }

    /**
     * Keep which of the two routes of one form was sent to.
     *
     * @param  string  $route  `first` or `second`.
     */
    public function route(string $route): void
    {
        $this->keep(['routed' => $route] + $this->held());
    }

    /**
     * Whether the sample is started: Start was pressed and not undone.
     */
    public function started(): bool
    {
        return $this->held()['started'];
    }

    /**
     * Start the sample, or undo it where it is started.
     *
     * @return bool Whether it is started now.
     */
    public function toggleStarted(): bool
    {
        $started = ! $this->held()['started'];
        $this->keep(['started' => $started] + $this->held());

        return $started;
    }

    /**
     * Whether the sample code is shown.
     */
    public function codeShown(): bool
    {
        return $this->held()['code'];
    }

    /**
     * Show the sample code, or close it where it is shown.
     *
     * @return bool Whether it is shown now.
     */
    public function toggleCode(): bool
    {
        $shown = ! $this->held()['code'];
        $this->keep(['code' => $shown] + $this->held());

        return $shown;
    }

    /**
     * What the session holds, each part as it was kept or as it starts.
     *
     * @return array{here: list<int>, note: string, guests: int, files: list<int>, sent: int, reached: int, routed: string, started: bool, code: bool, counted: int}
     */
    private function held(): array
    {
        $kept = $this->session->get(self::KEY);
        $kept = is_array($kept) ? $kept : [];
        $whole = static fn (mixed $values): array => is_array($values) ? array_values(array_filter($values, 'is_int')) : [];

        return [
            'here' => array_key_exists('here', $kept) ? $whole($kept['here']) : self::START['here'],
            'note' => is_string($kept['note'] ?? null) ? $kept['note'] : self::START['note'],
            'guests' => is_int($kept['guests'] ?? null) ? $kept['guests'] : self::START['guests'],
            'files' => array_key_exists('files', $kept) ? $whole($kept['files']) : self::START['files'],
            'sent' => is_int($kept['sent'] ?? null) ? $kept['sent'] : self::START['sent'],
            'reached' => is_int($kept['reached'] ?? null) ? $kept['reached'] : self::START['reached'],
            'routed' => is_string($kept['routed'] ?? null) ? $kept['routed'] : self::START['routed'],
            'started' => is_bool($kept['started'] ?? null) ? $kept['started'] : self::START['started'],
            'code' => is_bool($kept['code'] ?? null) ? $kept['code'] : self::START['code'],
            'counted' => is_int($kept['counted'] ?? null) ? $kept['counted'] : self::START['counted'],
        ];
    }

    /**
     * Keep what the samples hold.
     *
     * @param  array{here: list<int>, note: string, guests: int, files: list<int>, sent: int, reached: int, routed: string, started: bool, code: bool, counted: int}  $held  What they hold.
     */
    private function keep(array $held): void
    {
        $this->session->put(self::KEY, $held);
    }
}
