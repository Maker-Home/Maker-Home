<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\ApiClient\ApiClient;
use App\ApiClient\ReportList;

/**
 * The reports the signed-in person may run, as the API's catalogue lists them (docs/design.md REP-7,
 * listReports), one for each request: the catalogue holds exactly the reports its caller may run, by the
 * check a run makes first, so a report a person holds the permission of for some records alone is left
 * out. The bar of a list asks it whether Export is drawn to be pressed ({@see ListBars::bar()}). It reads
 * the catalogue at most once in a request, and only when asked, which the bar does only for a list with a
 * report and a person who holds the permission that runs reports. A refusal is never read as an answer:
 * where the catalogue cannot be read, it knows nothing.
 */
final class RunnableReports
{
    /** @var ?array<string, true> The keys the catalogue lists; null where it could not be read. */
    private ?array $keys = null;

    /** Whether the catalogue was read in this request. */
    private bool $read = false;

    /**
     * @param  ApiClient  $api  The API, as the person signed in.
     */
    public function __construct(private readonly ApiClient $api) {}

    /**
     * Whether the person may run a report.
     *
     * @param  string  $reportKey  The report's key.
     * @return ?bool True where the catalogue lists it, false where it does not; null where the catalogue
     *               was refused or could not be read.
     */
    public function may(string $reportKey): ?bool
    {
        if (! $this->read) {
            $this->read = true;
            $listed = $this->api->listReports();
            if ($listed instanceof ReportList) {
                $this->keys = [];
                foreach ($listed->items as $report) {
                    $this->keys[$report->key] = true;
                }
            }
        }

        return $this->keys === null ? null : isset($this->keys[$reportKey]);
    }
}
