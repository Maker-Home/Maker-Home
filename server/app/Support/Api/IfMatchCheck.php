<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\PathRecordResource;
use App\Contracts\ShapedPathRecordResource;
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
 * registered answer ({@see PathRecordResource}), which locks the record's row to the commit, so the check and the
 * write cannot be separated, and writes it as the answer writer writes an answer, recording nothing.
 *
 * The rule is about the version the caller drew. Where that answer is none, because the caller may not read the
 * record, they drew no version and there is nothing to compare: nothing is asked of them, a header they sent is
 * ignored, and the write goes on to its own rules. Of a caller who is given the record, the write is refused
 * `ifMatchNeeded` without the header, `invalidArgument` naming `If-Match` for a header that is not one tag as a record
 * carries it, and `changedSinceRead` for a tag other than the record's, built in the shape the tag's mark
 * names: the read, or a list's row. The layer then rolls the transaction back, so nothing is written. Which
 * callers are asked is decided here, per caller, by what their read would give them, and never by anything the
 * caller sends: every operation that declares the tag is held to it alike. An answer given to the caller that
 * carries no tag is a fault of the build, never a pass, and fails loudly.
 *
 * A record given in several shapes ({@see ShapedPathRecordResource}) takes the tag of any shape the caller is
 * given. Under the one lock its answer took, the shapes of that caller whose mark matches the tag's are built
 * in their fixed order, and the first that is equal lets the write go on: a tag is taken only where its own
 * shape is unchanged for this caller. A caller given any shape is asked the tag, and one given none is asked
 * nothing. A record with one shape is checked as above, and nothing else.
 */
final readonly class IfMatchCheck
{
    /**
     * @param  PathRecords  $paths  Holds each record's registered answer.
     * @param  ResponseWriter  $writer  Writes the record as the caller is given it.
     * @param  OperationDeclarations  $operations  Names the operation in the fault of an answer with no tag.
     */
    public function __construct(
        private PathRecords $paths,
        private ResponseWriter $writer,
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
        $recordResource = $this->paths->getResource($sent->of);
        if ($recordResource instanceof ShapedPathRecordResource) {
            return $this->refusalOfShapes($recordResource, $sent, $caller, $request);
        }
        $answer = $recordResource->lockAndGet(ResolvedPath::of($request), $caller);
        $row = $sent->tag !== null && RecordTag::isTag($sent->tag) && RecordTag::isRowTag($sent->tag);
        if ($answer === null) {
            return null;
        }
        $tag = $this->writer->tagOf($answer, $caller, $row);
        // A record the answer writer withholds from the caller whole (every field of a class they do not see) is
        // not given to them: they drew no version, so nothing is asked, and the write's own answer is withheld.
        if ($tag === null && ! $this->writer->gives($answer, $caller, $row)) {
            return null;
        }
        if ($tag === null) {
            throw new \LogicException("{$this->operationOf($request)} takes the tag of {$sent->of}, and the answer of it given to the caller, ".$answer::class.', carries none.');
        }
        if ($sent->tag === null) {
            return StandardRefusals::ifMatchNeeded();
        }
        if (! RecordTag::isTag($sent->tag)) {
            return StandardRefusals::ifMatchMalformed();
        }

        return hash_equals($tag, $sent->tag) ? null : StandardRefusals::changedSinceRead();
    }

    /**
     * Why the write may not go on, for a record given in several shapes: none where the tag sent is that of one
     * of the caller's shapes as it stands now, or where the caller is given none of them.
     *
     * @param  ShapedPathRecordResource  $recordResource  The record's answer.
     * @param  IfMatchTag  $sent  What the write sent.
     * @param  Caller  $caller  Who is calling.
     * @param  Request  $request  The request.
     *
     * @throws \LogicException When a shape given to the caller carries no tag, or is not one the answer declares.
     */
    private function refusalOfShapes(ShapedPathRecordResource $recordResource, IfMatchTag $sent, Caller $caller, Request $request): ?Refusal
    {
        $shapes = $recordResource->lockAndGet(ResolvedPath::of($request), $caller);
        if ($shapes === null) {
            return null;
        }
        $tag = $sent->tag;
        if ($tag === null || ! RecordTag::isTag($tag)) {
            if (! $this->givesAny($shapes->shapes, $recordResource, $caller, $request, $sent->of)) {
                return null;
            }

            return $tag === null ? StandardRefusals::ifMatchNeeded() : StandardRefusals::ifMatchMalformed();
        }
        $row = RecordTag::isRowTag($tag);
        $given = false;
        foreach ($shapes->marked($row) as $shape) {
            $built = $this->shapeTag($shape, $recordResource, $caller, $request, $sent->of);
            if ($built === null) {
                continue;
            }
            if (hash_equals($built, $tag)) {
                return null;
            }
            $given = true;
        }

        return $given || $this->givesAny($shapes->marked(! $row), $recordResource, $caller, $request, $sent->of) ? StandardRefusals::changedSinceRead() : null;
    }

    /**
     * Whether the caller is given any of some shapes, built in their order until one is.
     *
     * @param  list<RecordShape>  $shapes  The shapes.
     * @param  ShapedPathRecordResource  $recordResource  The record's answer, which declares its shapes.
     * @param  Caller  $caller  Who is calling.
     * @param  Request  $request  The request, which names the operation in a fault.
     * @param  string  $of  The name the tag is of.
     */
    private function givesAny(array $shapes, ShapedPathRecordResource $recordResource, Caller $caller, Request $request, string $of): bool
    {
        foreach ($shapes as $shape) {
            if ($this->shapeTag($shape, $recordResource, $caller, $request, $of) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * One shape's tag as the caller is given it now; null where the caller is not given it.
     *
     * @param  RecordShape  $shape  The shape.
     * @param  ShapedPathRecordResource  $recordResource  The record's answer, which declares its shapes.
     * @param  Caller  $caller  Who is calling.
     * @param  Request  $request  The request, which names the operation in a fault.
     * @param  string  $of  The name the tag is of.
     *
     * @throws \LogicException When the shape is not one the answer declares, or is given and carries no tag.
     */
    private function shapeTag(RecordShape $shape, ShapedPathRecordResource $recordResource, Caller $caller, Request $request, string $of): ?string
    {
        if (! in_array($shape->class, $recordResource->shapes(), true)) {
            throw new \LogicException("The record {$of} is given in a shape it does not declare, {$shape->class}.");
        }
        $built = $shape->build();
        if ($built === null) {
            return null;
        }

        return $this->writer->tagOf($built, $caller, $shape->row) ?? throw new \LogicException("{$this->operationOf($request)} takes the tag of {$of}, and its shape given to the caller, ".$built::class.', carries none.');
    }

    /**
     * The operation a request is, as a fault names it.
     *
     * @param  Request  $request  The request.
     */
    private function operationOf(Request $request): string
    {
        $route = $request->route();

        return $route instanceof Route ? ($this->operations->operationId($route) ?? $route->uri()) : 'an operation';
    }
}
