<?php

declare(strict_types=1);

namespace Tests\Support\Seams;

use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\SignIn\SinglePurposeLinkKind;

/**
 * Single-purpose links for a test: each issue answers a new secret of its own and is kept, so a test reads
 * which link went with which record.
 */
final class FakeSinglePurposeLinks implements SinglePurposeLinks
{
    /** @var array<string, array{kind: SinglePurposeLinkKind, recordId: string}> Each link issued, by its secret. */
    public array $issued = [];

    /**
     * Issue a link.
     *
     * @param  SinglePurposeLinkKind  $kind  The kind.
     * @param  string  $recordId  The record it is for.
     */
    #[\Override]
    public function issue(SinglePurposeLinkKind $kind, string $recordId): string
    {
        $secret = 'sampleLinkSecret'.(count($this->issued) + 1).bin2hex(random_bytes(8));
        $this->issued[$secret] = ['kind' => $kind, 'recordId' => $recordId];

        return $secret;
    }
}
