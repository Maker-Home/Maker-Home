<?php

declare(strict_types=1);

namespace App\Support\Api;

use Symfony\Component\HttpFoundation\Response;

/**
 * The `ETag` header of an answer (docs/design.md API-26, RFC 9110 section 8.8.3): the top-level `etag` of a
 * JSON object body, set wherever an answer is written ({@see ResponseWriter}) and on a kept answer given
 * again for a repeat ({@see StoredResponse}), so the header is read from the body alone and a repeat carries
 * it too. A page of a list, a refusal and a body that is no JSON object carry none.
 */
final class EntityTagHeader
{
    /** The header. */
    public const string HEADER = 'ETag';

    /**
     * The response, with `ETag` set from its body's top-level `etag` where it has one.
     *
     * @param  Response  $response  The answer.
     */
    public static function set(Response $response): Response
    {
        $type = (string) $response->headers->get('Content-Type');
        $body = $response->getContent();
        if (! str_starts_with($type, 'application/json') || ! is_string($body) || ! str_starts_with($body, '{')) {
            return $response;
        }
        try {
            $decoded = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $response;
        }
        $tag = $decoded instanceof \stdClass ? ($decoded->{RecordTag::FIELD} ?? null) : null;
        if (is_string($tag)) {
            $response->headers->set(self::HEADER, $tag);
        }

        return $response;
    }
}
