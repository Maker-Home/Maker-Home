<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Badge;

use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Support\Portal\PortalRefusals;
use Illuminate\Http\JsonResponse;

/**
 * `GET /portal/badge/enrollments/{badgeEnrollmentId}`: whether one of the signed-in person's phones is
 * still enrolled, for the badge page to ask whenever it has the network (docs/design.md ACC-28, POR-5,
 * `listBadgeEnrollments`, which the server offers in place of a read of one). The enrollment is looked
 * for among the person's own, newest first, a page at a time; one that is not theirs, or is revoked, is
 * not enrolled.
 *
 * It answers JSON and is never stored: `{"personId", "enrolled": <true or false>}`, so the page acts only
 * where the person signed in is the one the phone's badge is for; or a refusal, as
 * `{"refused": <code>, "message": <the sentence for the person>}`.
 */
final readonly class ShowEnrollment
{
    /** The most pages of the person's phones it reads. */
    private const int MOST_PAGES = 10;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  Whose phones these are.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what a person sees.
     */
    public function __construct(
        private ApiPool $pool,
        private PortalPerson $person,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * Whether the phone is enrolled.
     *
     * @param  string  $badgeEnrollmentId  The enrollment's id.
     */
    public function __invoke(string $badgeEnrollmentId): JsonResponse
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->refused($token ?? PortalRefusals::unreadable(), 'readCurrentToken');
        }
        $cursor = null;
        $pages = 0;
        do {
            $list = $this->pool->listBadgeEnrollments($token->person->id, $cursor)->answer();
            if ($list instanceof Refusal) {
                return $this->refused($list, 'listBadgeEnrollments');
            }
            foreach ($list->items as $enrollment) {
                if ($enrollment->id === $badgeEnrollmentId) {
                    return self::respond($token->person->id, $enrollment->revokedAt === null);
                }
            }
            $cursor = $list->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return self::respond($token->person->id, false);
    }

    /**
     * The answer.
     *
     * @param  string  $personId  The signed-in person's id.
     * @param  bool  $enrolled  Whether the phone is enrolled.
     */
    private static function respond(string $personId, bool $enrolled): JsonResponse
    {
        return new JsonResponse(['personId' => $personId, 'enrolled' => $enrolled], 200, ['Cache-Control' => 'no-store']);
    }

    /**
     * A refusal as the badge's script reads it.
     *
     * @param  Refusal  $refusal  The refusal.
     * @param  string  $operationId  The operation that refused, for the log.
     */
    private function refused(Refusal $refusal, string $operationId): JsonResponse
    {
        $shown = $this->refusals->forPerson($refusal, $operationId);

        return new JsonResponse(['refused' => $shown->code, 'message' => $shown->message], AdminResponses::statusOf($shown), ['Cache-Control' => 'no-store']);
    }
}
