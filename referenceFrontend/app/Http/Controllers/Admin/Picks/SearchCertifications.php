<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Picks;

use App\ApiClient\ApiPool;
use App\ApiClient\Certification;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Support\Admin\RespondsWith;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET|POST /admin/picks/certifications`: the certifications whose name holds the words searched for, for a line
 * of pills that adds one (a course's Prerequisites, Grants certifications and Refreshes certifications,
 * docs/design.md EVT-1, CERT-1): the server's own search of listCertifications, without the retired ones
 * ({@see PickSearch}). Each names the course that grants it and the one that refreshes it, where one does, so
 * an admin sees what adding it to a course moves ({@see linked()}).
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class SearchCertifications
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together, with the organization the shell draws.
     * @param  PickSearch  $search  The page.
     */
    public function __construct(
        private ApiPool $pool,
        private PickSearch $search,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words in its query.
     */
    public function __invoke(Request $request): Response
    {
        return $this->search->page($request, 'Add a certification', ['listCertifications'], function (string $words): array|Refusal {
            $listed = $this->pool->listCertifications($words === '' ? null : $words, limit: PickSearch::MOST * 2)->answer();
            if ($listed instanceof Refusal) {
                return $listed;
            }
            $things = array_map(static fn (Certification $certification): array => ['id' => $certification->id, 'name' => $certification->name, 'type' => self::linked($certification)], array_values(array_filter($listed->items, static fn (Certification $certification): bool => $certification->retiredAt === null)));

            return PickSearch::matching($things, '');
        }, 'listCertifications');
    }

    /**
     * The courses a certification is linked to, in words: `Granted by Laser basics`, `Refreshed by Laser
     * refresher`, or both joined; null where no course grants or refreshes it.
     *
     * @param  Certification  $certification  The certification.
     */
    public static function linked(Certification $certification): ?string
    {
        $parts = [];
        if ($certification->course !== null) {
            $parts[] = 'Granted by '.$certification->course->name;
        }
        if ($certification->refresherCourse !== null) {
            $parts[] = ($parts === [] ? 'Refreshed by ' : 'refreshed by ').$certification->refresherCourse->name;
        }

        return $parts === [] ? null : implode(', ', $parts);
    }
}
