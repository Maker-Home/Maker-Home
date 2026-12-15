<?php

declare(strict_types=1);

namespace App\Services\DevBar;

use App\Services\Api\ApiCallLog;
use App\Support\Admin\SystemWords;
use App\Support\Api\ApiCallRecord;

/**
 * What the development bar draws of a page's calls to the API (docs/design.md section 5.4), worked out
 * from the request's log ({@see ApiCallLog}): the closed strip's words and its small stacked bar of the
 * page, and the open table's rows, each call with its bar on one timeline. The timeline is the request's,
 * from its start to now, and a call's bar stands where the call went out: the server's boot, the server's
 * work with its database's time as a strip along it, and the wire, as the answer's `Server-Timing` header
 * gives them; a refused or failed call's work is drawn as refused. A call with no start or no timing is
 * one plain bar of its time, from its start or else from the axis's start. The calls of the request that
 * redirected here are a group of their own, on that request's own timeline. The Page row draws the
 * frontend's own time, the page's less the time it waited for its calls, at either end of the calls' span.
 *
 * A bar's place and width are given as a share of its timeline, in percent, which the bar's script sets
 * on the element; nothing here is markup.
 *
 * @phpstan-type Segment array{phase: string, start: float, width: float}
 * @phpstan-type Row array{number: int, call: ApiCallRecord, title: string, segments: list<Segment>}
 * @phpstan-type Tick array{at: float, label: string}
 */
final readonly class DevBarTimeline
{
    /** The phase of the server's boot. */
    public const string BOOT = 'boot';

    /** The phase of the server's work. */
    public const string WORK = 'work';

    /** The phase of the database's statements, drawn along the server's work. */
    public const string DATABASE = 'database';

    /** The phase of the wire, the call's time outside the server's. */
    public const string WIRE = 'wire';

    /** The phase of the frontend's own time. */
    public const string FRONTEND = 'frontend';

    /** The span of the page in which its calls ran. */
    public const string PAGE = 'page';

    /** A refused or failed call's work. */
    public const string FAILED = 'failed';

    /** A call whose start or timing is not known, drawn whole. */
    public const string PLAIN = 'plain';

    /**
     * @param  float  $pageMilliseconds  How long the page has run, in milliseconds.
     * @param  int  $count  How many calls the bar lists.
     * @param  int  $waitedMilliseconds  How long the page waited for them, in whole milliseconds.
     * @param  int  $failed  How many of them were refused or failed.
     * @param  list<Segment>  $strip  The closed strip's small stacked bar of the page.
     * @param  string  $stripTitle  The exact numbers of that bar.
     * @param  list<Tick>  $ticks  The timeline's axis, for this page's calls.
     * @param  ?float  $carriedMilliseconds  The length of the request that redirected here, where it had calls.
     * @param  list<Row>  $carried  The calls of that request, on its own timeline.
     * @param  list<Row>  $rows  This page's calls.
     * @param  list<Segment>  $pageSegments  The Page row's bar.
     * @param  string  $pageSummary  The Page row's account of the server's, the database's and the frontend's time.
     */
    public function __construct(
        public float $pageMilliseconds,
        public int $count,
        public int $waitedMilliseconds,
        public int $failed,
        public array $strip,
        public string $stripTitle,
        public array $ticks,
        public ?float $carriedMilliseconds,
        public array $carried,
        public array $rows,
        public array $pageSegments,
        public string $pageSummary,
    ) {}

    /**
     * The timeline of the calls a request's log holds, as of now.
     *
     * @param  ApiCallLog  $log  The request's calls.
     */
    public static function of(ApiCallLog $log): self
    {
        $shown = $log->shown();
        $made = $log->made();
        $carried = array_values(array_filter($shown, static fn (ApiCallRecord $call): bool => $call->beforeRedirect));
        $page = $log->pageMilliseconds() ?? 0.0;
        $axis = max($page, self::end($made));
        $carriedAxis = $carried === [] ? null : max($log->carriedMilliseconds() ?? 0.0, self::end($carried));
        $frontend = max(0.0, $page - $log->waitedHereMilliseconds());
        $number = 0;
        $carriedRows = [];
        foreach ($carried as $call) {
            $carriedRows[] = self::row(++$number, $call, (float) $carriedAxis);
        }
        $rows = [];
        foreach ($made as $call) {
            $rows[] = self::row(++$number, $call, $axis);
        }
        [$strip, $stripTitle] = self::strip($shown, $frontend);

        return new self(
            $page,
            count($shown),
            $log->waitedMilliseconds(),
            count(array_filter($shown, static fn (ApiCallRecord $call): bool => $call->failed())),
            $strip,
            $stripTitle,
            self::ticks($axis),
            $carriedAxis,
            $carriedRows,
            $rows,
            self::pageSegments($made, $axis),
            self::pageSummary($made, $frontend),
        );
    }

    /**
     * The closed strip's first words: the page's time.
     */
    public function pageWords(): string
    {
        return 'Page '.SystemWords::number($this->pageMilliseconds).' ms';
    }

    /**
     * The closed strip's words of the calls: how many, and how long the page waited for them.
     */
    public function callWords(): string
    {
        return $this->count === 0
            ? 'No API calls'
            : SystemWords::count($this->count, 'API call', 'API calls').', '.SystemWords::number($this->waitedMilliseconds).' ms';
    }

    /**
     * The Page row's hover: its time, then its account.
     */
    public function pageTitle(): string
    {
        return $this->pageWords().' · '.$this->pageSummary;
    }

    /**
     * The table's groups of rows, in order: where calls were carried from the request that redirected
     * here, theirs under a heading with that request's length, then this page's under its own; else this
     * page's alone, with no heading.
     *
     * @return list<array{heading: ?string, rows: list<Row>}>
     */
    public function groups(): array
    {
        if ($this->carried === []) {
            return [['heading' => null, 'rows' => $this->rows]];
        }

        return [
            ['heading' => 'The form that sent you here (its own '.SystemWords::number((float) $this->carriedMilliseconds).' ms)', 'rows' => $this->carried],
            ['heading' => 'This page', 'rows' => $this->rows],
        ];
    }

    /**
     * The words a person reads of a call's operation.
     *
     * @param  ApiCallRecord  $call  The call.
     */
    public static function operation(ApiCallRecord $call): string
    {
        return $call->operation === '' ? 'Operation not known' : $call->operation;
    }

    /**
     * One call's row: its number, its hover with the exact numbers, and its bar.
     *
     * @param  int  $number  Its number in the bar.
     * @param  ApiCallRecord  $call  The call.
     * @param  float  $axis  The length of its timeline, in milliseconds.
     * @return Row
     */
    private static function row(int $number, ApiCallRecord $call, float $axis): array
    {
        $title = self::operation($call).' '.SystemWords::number($call->milliseconds).' ms';
        $start = $call->startedMilliseconds;
        $server = $call->serverMilliseconds;
        if ($start === null || $server === null) {
            return ['number' => $number, 'call' => $call, 'title' => $title,
                'segments' => [self::segment($call->failed() ? self::FAILED : self::PLAIN, $start ?? 0.0, $call->milliseconds, $axis)]];
        }
        $boot = (float) $call->bootMilliseconds;
        $work = max(0.0, $server - $boot);
        $database = (float) $call->databaseMilliseconds;
        $wire = (float) $call->wireMilliseconds();
        $title .= ' · Server boot '.SystemWords::number($boot).' ms · Server work '.SystemWords::number($work).' ms · Database '
            .SystemWords::number($database, 1).' ms, '.SystemWords::count((int) $call->statements, 'statement', 'statements')
            .' · Wire '.SystemWords::number($wire).' ms';
        $segments = [self::segment(self::BOOT, $start, $boot, $axis), self::segment($call->failed() ? self::FAILED : self::WORK, $start + $boot, $work, $axis)];
        if (! $call->failed() && $database > 0) {
            $segments[] = self::segment(self::DATABASE, $start + $boot, min($database, $work), $axis);
        }
        $segments[] = self::segment(self::WIRE, $start + $server, $wire, $axis);

        return ['number' => $number, 'call' => $call, 'title' => $title, 'segments' => $segments];
    }

    /**
     * The closed strip's stacked bar of the page: the frontend's own time, the server's boot and work, and
     * the refused or failed calls' time, each as its share of their sum.
     *
     * @param  list<ApiCallRecord>  $calls  The calls the bar lists.
     * @param  float  $frontend  The frontend's own time, in milliseconds.
     * @return array{0: list<Segment>, 1: string} The bar, and its exact numbers.
     */
    private static function strip(array $calls, float $frontend): array
    {
        $boot = 0.0;
        $work = 0.0;
        $failed = 0.0;
        foreach ($calls as $call) {
            if ($call->failed()) {
                $failed += $call->serverMilliseconds ?? $call->milliseconds;
            } elseif ($call->serverMilliseconds !== null) {
                $boot += (float) $call->bootMilliseconds;
                $work += max(0.0, $call->serverMilliseconds - (float) $call->bootMilliseconds);
            }
        }
        $title = 'Frontend '.SystemWords::number($frontend).' ms · Server boot '.SystemWords::number($boot).' ms · Server work '.SystemWords::number($work).' ms';
        if ($failed > 0) {
            $title .= ' · Refused or failed '.SystemWords::number($failed).' ms';
        }
        $sum = $frontend + $boot + $work + $failed;
        $segments = [];
        $at = 0.0;
        foreach ([self::FRONTEND => $frontend, self::BOOT => $boot, self::WORK => $work, self::FAILED => $failed] as $phase => $milliseconds) {
            if ($milliseconds > 0) {
                $segments[] = self::segment($phase, $at, $milliseconds, $sum);
                $at += $milliseconds;
            }
        }

        return [$segments, $title];
    }

    /**
     * The Page row's bar: the frontend's own time before the first call went out and after the last came
     * back, and the calls' span between; the frontend's whole where no call's start is known.
     *
     * @param  list<ApiCallRecord>  $calls  This page's calls.
     * @param  float  $axis  The length of the page's timeline, in milliseconds.
     * @return list<Segment>
     */
    private static function pageSegments(array $calls, float $axis): array
    {
        $starts = array_values(array_filter(array_map(static fn (ApiCallRecord $call): ?float => $call->startedMilliseconds, $calls), is_float(...)));
        if ($starts === []) {
            return [self::segment(self::FRONTEND, 0.0, $axis, $axis)];
        }
        $first = min($starts);
        $last = self::end($calls);

        return [
            self::segment(self::FRONTEND, 0.0, $first, $axis),
            self::segment(self::PAGE, $first, $last - $first, $axis),
            self::segment(self::FRONTEND, $last, $axis - $last, $axis),
        ];
    }

    /**
     * The Page row's account: the server's time and its database's over this page's calls, where the
     * server said them, and the frontend's own time.
     *
     * @param  list<ApiCallRecord>  $calls  This page's calls.
     * @param  float  $frontend  The frontend's own time, in milliseconds.
     */
    private static function pageSummary(array $calls, float $frontend): string
    {
        $timed = array_values(array_filter($calls, static fn (ApiCallRecord $call): bool => $call->serverMilliseconds !== null));
        $frontendWords = 'Frontend '.SystemWords::number($frontend).' ms';
        if ($timed === []) {
            return $frontendWords;
        }
        $server = array_sum(array_map(static fn (ApiCallRecord $call): float => (float) $call->serverMilliseconds, $timed));
        $database = array_sum(array_map(static fn (ApiCallRecord $call): float => (float) $call->databaseMilliseconds, $timed));
        $statements = array_sum(array_map(static fn (ApiCallRecord $call): int => (int) $call->statements, $timed));

        return 'Server '.SystemWords::number($server).' ms · Database '.SystemWords::number($database, 1).' ms, '
            .SystemWords::count($statements, 'statement', 'statements').' · '.$frontendWords;
    }

    /**
     * The axis of a timeline: a tick at its start, each quarter and its end, the end with its unit.
     *
     * @param  float  $axis  Its length, in milliseconds.
     * @return list<Tick>
     */
    private static function ticks(float $axis): array
    {
        $ticks = [];
        foreach ([0, 1, 2, 3, 4] as $quarter) {
            $label = SystemWords::number($axis * $quarter / 4);
            $ticks[] = ['at' => $quarter * 25.0, 'label' => match ($quarter) {
                0 => '0',
                4 => $label.' ms',
                default => $label,
            }];
        }

        return $ticks;
    }

    /**
     * When the last of some calls came back, in milliseconds from their request's start; 0 where none
     * has a start.
     *
     * @param  list<ApiCallRecord>  $calls  The calls.
     */
    private static function end(array $calls): float
    {
        $end = 0.0;
        foreach ($calls as $call) {
            if ($call->startedMilliseconds !== null) {
                $end = max($end, $call->startedMilliseconds + $call->milliseconds);
            }
        }

        return $end;
    }

    /**
     * A part of a bar, as its share of its timeline, kept within it.
     *
     * @param  string  $phase  What it is.
     * @param  float  $start  Where it starts, in milliseconds.
     * @param  float  $milliseconds  How long it is.
     * @param  float  $axis  The length of its timeline, in milliseconds.
     * @return Segment
     */
    private static function segment(string $phase, float $start, float $milliseconds, float $axis): array
    {
        if ($axis <= 0) {
            return ['phase' => $phase, 'start' => 0.0, 'width' => 0.0];
        }
        $at = min(100.0, max(0.0, $start / $axis * 100));

        return ['phase' => $phase, 'start' => round($at, 2), 'width' => round(min(100.0 - $at, max(0.0, $milliseconds / $axis * 100)), 2)];
    }
}
