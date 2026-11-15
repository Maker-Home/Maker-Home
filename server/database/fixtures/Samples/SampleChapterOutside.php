<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

/**
 * A chapter of the sample set that asks a plugin at the real now, which it does outside any transaction, as
 * the system's own calls to a plugin are made (docs/design.md PAY-16): a plugin keeps what it is told only
 * once the transaction it was told in has ended. The loader runs it after the walk and before the chapters
 * catch up, so what it makes is there for them.
 */
interface SampleChapterOutside extends SampleChapter
{
    /**
     * Make what the chapter makes by asking a plugin, outside any transaction; each write opens its own.
     *
     * @param  SampleContext  $context  The load.
     * @return int How many records it made.
     */
    public function outside(SampleContext $context): int;
}
