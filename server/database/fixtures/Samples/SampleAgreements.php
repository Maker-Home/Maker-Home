<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\Agreements\AgreementRequiredFor;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use Database\Fixtures\AgreementFixture;

/**
 * The sample set's two agreements, the liability waiver and the member agreement (docs/design.md CNT-7,
 * AGR-1): documents that must be signed, each found by the title and the text of its first version, which
 * {@see SampleSetWords::AGREEMENTS} holds, and made where none is, so a second load makes none and a load over
 * an older one finds the agreements it moved into the documents. A test that lists the liability waiver before
 * a load finds or makes it here, and the load finds the same one. Each is required for what
 * {@see self::REQUIRED_FOR} says, set again where it is not, so a second load changes nothing. The caller sets who is acting.
 */
final readonly class SampleAgreements
{
    /** The key of the set's liability waiver, which the site lists, one of {@see SampleSetWords::AGREEMENTS}. */
    public const string WAIVER = 'liabilityWaiver';

    /** What each of the set's agreements is required for (AGR-4): the waiver for all three, the member agreement for membership. */
    private const array REQUIRED_FOR = [
        self::WAIVER => [AgreementRequiredFor::Membership, AgreementRequiredFor::Events, AgreementRequiredFor::Access],
        'memberAgreement' => [AgreementRequiredFor::Membership],
    ];

    /**
     * @param  AgreementFixture  $agreements  Makes one.
     */
    public function __construct(private AgreementFixture $agreements) {}

    /**
     * The set's liability waiver, found or made.
     *
     * @throws \LogicException When it is refused.
     */
    public function liabilityWaiver(): Document
    {
        return $this->findOrMake(self::WAIVER);
    }

    /**
     * One of the set's agreements, found or made.
     *
     * @param  string  $key  Its key in {@see SampleSetWords::AGREEMENTS}.
     * @return array{0: Document, 1: bool} The agreement, and whether it was made now.
     *
     * @throws \LogicException When the key names none of the set's, or the agreement is refused.
     */
    public function found(string $key): array
    {
        [$title, $text] = SampleSetWords::AGREEMENTS[$key] ?? throw new \LogicException("The sample set has no agreement {$key}.");
        $first = (new DocumentVersion)->newQuery()->join('documents', 'documents.id', '=', 'document_versions.document_id')
            ->where('documents.signing', true)->where('document_versions.number', 1)
            ->where('document_versions.title', $title)->where('document_versions.body', $text)
            ->orderBy('documents.id')->value('documents.id');
        $found = $first === null ? null : (new Document)->newQuery()->whereKey($first)->first();

        $requiredFor = self::REQUIRED_FOR[$key];
        if ($found === null) {
            return [$this->agreements->make($title, $text, requiredFor: $requiredFor), true];
        }
        if ($found->requiredFor() !== $requiredFor) {
            $found = $this->agreements->terms($found, $requiredFor, $found->signing_lifetime_days);
        }

        return [$found, false];
    }

    /**
     * One of the set's agreements, found or made.
     *
     * @param  string  $key  Its key in {@see SampleSetWords::AGREEMENTS}.
     *
     * @throws \LogicException When the key names none of the set's, or the agreement is refused.
     */
    public function findOrMake(string $key): Document
    {
        return $this->found($key)[0];
    }
}
