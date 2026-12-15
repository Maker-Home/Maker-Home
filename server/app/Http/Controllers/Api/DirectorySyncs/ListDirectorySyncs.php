<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\DirectorySyncs;

use App\Http\Requests\DirectorySyncs\ListDirectorySyncsRequest;
use App\Http\Resources\DirectorySyncs\DirectorySync;
use App\Services\DirectorySyncs\DirectorySyncResources;
use App\Services\DirectorySyncs\DirectorySyncs;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the directory syncs (docs/design.md SLK-4): the Channels page reads it, and a program's page
 * reads those of its set. By the channel's name, each with the set it follows and how its last run went.
 */
final readonly class ListDirectorySyncs
{
    /**
     * @param  DirectorySyncs  $channels  The channels.
     * @param  DirectorySyncResources  $resources  Each row.
     */
    public function __construct(
        private DirectorySyncs $channels,
        private DirectorySyncResources $resources,
    ) {}

    /**
     * One page of them.
     *
     * @param  ListDirectorySyncsRequest  $request  The filters and the page.
     * @return Page<DirectorySync>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListDirectorySyncsRequest $request): Page|Refusal
    {
        $page = $this->channels->page($request->page(), $request->set(), $request->recordId());
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->resources->many($page->items));
    }
}
