<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Services\Ledger\Ledger;

/**
 * A chapter of the sample set whose acts through the walk, and whose catching up, write for several payers
 * one after another, as people register for a class one by one or a source raises each member's renewal.
 * The loader runs those outside any transaction, so each write opens its own and holds one payer's ledger
 * lock at a time, in the ledger's one order of locks ({@see Ledger}); a step of several payers in one
 * transaction would ask the next payer's ledger lock while it holds the last one's row. Its start is made
 * in a transaction, as every chapter's is. A step that fails keeps what its writes made before it, and a
 * later load makes the rest, since a chapter makes only what is not there.
 */
interface SampleChapterOfManyPayers extends SampleChapter {}
