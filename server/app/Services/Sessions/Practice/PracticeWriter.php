<?php

declare(strict_types=1);

namespace App\Services\Sessions\Practice;

use App\Support\Api\Caller;
use App\Support\Api\ResponseWriter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The answer writer of the practice session (docs/design.md EVT-48): the one that writes every operation's
 * answer, made in the events part's service provider to ask the permission function as it is asked of the
 * practice session's records ({@see PracticePermissions}) and to read the photos of the people an answer mentions
 * as the practice session has them ({@see PracticePhotoFiles}), so an answer gives the fields an instructor of a
 * real class is given, with its version tag, and no other. It notes no field as shown by a role, since nothing of
 * a person on record is shown.
 */
final readonly class PracticeWriter
{
    /**
     * @param  ResponseWriter  $writer  The answer writer made for the practice session.
     */
    public function __construct(private ResponseWriter $writer) {}

    /**
     * The answer to a request on the practice session.
     *
     * @param  object  $result  The resource, a refusal, a file or a response made already.
     * @param  Request  $request  The request, which carries the caller.
     */
    public function write(object $result, Request $request): Response
    {
        return $this->writer->write($result, $request);
    }

    /**
     * A record's fields as the caller is given them, as a refusal of a second check-in carries the check-in.
     *
     * @param  object  $resource  The record.
     * @param  Caller  $caller  Who is calling.
     * @return array<string, mixed>
     */
    public function fields(object $resource, Caller $caller): array
    {
        return $this->writer->fields($resource, $caller);
    }

    /**
     * A record's version tag as the caller is given it, in the shape named; null where it carries none or is not
     * given.
     *
     * @param  object  $resource  The record.
     * @param  Caller  $caller  Who is calling.
     * @param  bool  $row  Whether in the shape of a row of a list.
     */
    public function tagOf(object $resource, Caller $caller, bool $row): ?string
    {
        return $this->writer->tagOf($resource, $caller, $row);
    }
}
