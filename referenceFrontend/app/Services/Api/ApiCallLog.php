<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Http\Middleware\CarryApiCalls;
use App\Support\Api\ApiCallRecord;

/**
 * The calls to the API that one request of the frontend made, for the development bar (docs/design.md
 * D236, R571). It is one for the application and is begun again by each request
 * ({@see CarryApiCalls}), with the calls of the request that redirected to it.
 * Only the recording transport writes here, and only on a development site.
 */
final class ApiCallLog
{
    /** @var list<ApiCallRecord> The calls of the request before, which sent the browser here. */
    private array $carried = [];

    /** @var list<ApiCallRecord> The calls this request made, in order. */
    private array $made = [];

    /**
     * Begin a request: forget what the last one made, and keep the calls of the one that redirected here.
     *
     * @param  list<ApiCallRecord>  $carried  The calls of the request before.
     */
    public function begin(array $carried): void
    {
        $this->carried = $carried;
        $this->made = [];
    }

    /**
     * Add one call this request made.
     *
     * @param  ApiCallRecord  $call  The call.
     */
    public function record(ApiCallRecord $call): void
    {
        $this->made[] = $call;
    }

    /**
     * The calls this request made, without those carried to it.
     *
     * @return list<ApiCallRecord>
     */
    public function made(): array
    {
        return $this->made;
    }

    /**
     * Every call the page shows: those carried from the request before, then this request's, in order.
     *
     * @return list<ApiCallRecord>
     */
    public function shown(): array
    {
        return [...$this->carried, ...$this->made];
    }
}
