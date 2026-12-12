<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ClassRequests;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\ClassRequests\ClassRequestMessage;
use App\Models\ClassRequests\ClassRequest;
use App\Services\ClassRequests\ClassRequestMessageResources;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the messages about a class suggestion (docs/design.md EVT-17, EVT-46), the newest first: its thread between
 * the person who suggested it and the stewards of its area, each with who wrote it, what they were to the
 * suggestion then and its words. The person reads their own; a steward of its area and an admin who views every
 * class request read it too. A suggestion that names no area, and an ask for a course, have no thread and list
 * none; one that ended keeps its thread to read.
 */
final readonly class ListClassRequestMessages
{
    /**
     * @param  ClassRequestMessageResources  $resources  The messages, with their answers.
     */
    public function __construct(private ClassRequestMessageResources $resources) {}

    /**
     * One page of the messages.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  ClassRequest  $classRequestId  The suggestion the path names.
     * @return Page<ClassRequestMessage>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, ClassRequest $classRequestId): Page|Refusal
    {
        return $this->resources->page($classRequestId, $request->page(), Caller::of($request));
    }
}
