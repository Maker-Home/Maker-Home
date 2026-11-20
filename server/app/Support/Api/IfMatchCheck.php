<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\PathRecordAnswer;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\WrapInTransaction;
use App\Support\Refusal;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * The one place a write's `If-Match` is decided on (docs/design.md API-26, RFC 9110 section 13.1.1): the first
 * act inside the operation's transaction ({@see WrapInTransaction}), right after the reauthentication is
 * claimed, for a write that declares {@see RequireIfMatch::of()}.
 *
 * It takes the record from the path's records and builds its answer for the caller through the part's
 * registered answer ({@see PathRecordAnswer}), which locks the record's row to the commit, so the check and the
 * write cannot be separated, and writes it as the answer writer writes an answer, recording nothing.
 *
 * The rule is about the version the caller drew. Where that answer is none, because the caller may not read the
 * record, they drew no version and there is nothing to compare: nothing is asked of them, a header they sent is
 * ignored, and the write goes on to its own rules. Of a caller who is given the record, the write is refused
 * `ifMatchNeeded` without the header, `malformed` naming `If-Match` for a header that is not one tag as a record
 * carries it, and `changedSinceRead` for a tag other than the record's, built in the shape the tag's mark
 * names: the read, or a list's row. The layer then rolls the transaction back, so nothing is written. Which
 * callers are asked is decided here, per caller, by what their read would give them, and never by anything the
 * caller sends: every operation that declares the tag is held to it alike. An answer given to the caller that
 * carries no tag is a fault of the build, never a pass, and fails loudly.
 */
final readonly class IfMatchCheck
{
    /**
     * @param  PathRecords  $paths  Holds each record's registered answer.
     * @param  AnswerWriter  $writer  Writes the record as the caller is given it.
     * @param  OperationDeclarations  $operations  Names the operation in the fault of an answer with no tag.
     */
    public function __construct(
        private PathRecords $paths,
        private AnswerWriter $writer,
        private OperationDeclarations $operations,
    ) {}

    /**
     * Why the write may not go on: the caller is given the record, and sent no tag, one of another form, or one
     * the record has moved past. Null where the tag is the record's as the caller reads it now, where the caller
     * is not given the record, or where the write takes no tag.
     *
     * @param  Request  $request  The request, inside its transaction, past the step that kept the header.
     *
     * @throws \LogicException When the record's answer is given to the caller and carries no tag: the guard
     *                         would otherwise be off for every reader of it.
     */
    public function refusal(Request $request): ?Refusal
    {
        $sent = IfMatchTag::on($request);
        if ($sent === null) {
            return null;
        }
        $caller = Caller::of($request);
        $answer = $this->paths->answerFor($sent->of)->lockAndAnswer(ResolvedPath::of($request), $caller);
        $row = $sent->tag !== null && RecordTag::isTag($sent->tag) && RecordTag::isRowTag($sent->tag);
        if ($answer === null) {
            return null;
        }
        $tag = $this->writer->tagOf($answer, $caller, $row);
        if ($tag === null) {
            $route = $request->route();
            $operation = $route instanceof Route ? ($this->operations->operationId($route) ?? $route->uri()) : 'an operation';

            throw new \LogicException("{$operation} takes the tag of {$sent->of}, and the answer of it given to the caller, ".$answer::class.', carries none.');
        }
        if ($sent->tag === null) {
            return StandardRefusals::ifMatchNeeded();
        }
        if (! RecordTag::isTag($sent->tag)) {
            return StandardRefusals::ifMatchMalformed();
        }

        return hash_equals($tag, $sent->tag) ? null : StandardRefusals::changedSinceRead();
    }
}
