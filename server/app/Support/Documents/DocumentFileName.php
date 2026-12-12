<?php

declare(strict_types=1);

namespace App\Support\Documents;

use App\Contracts\Permissions\AgreementManagedRecord;
use App\Contracts\Permissions\CertificationStewardedRecord;
use App\Models\Documents\Document;

/**
 * The name a file is put at on a document, as a path names it (docs/design.md CNT-1): letters, digits, dots,
 * hyphens and underscores, beginning with a letter or a digit, so it is one plain path segment and a name
 * a browser saves a download under as it is. As a path names it, it is a name on the document the path names,
 * and is written by whoever writes that document: by whoever manages agreements where it must be signed.
 */
final readonly class DocumentFileName implements AgreementManagedRecord, CertificationStewardedRecord
{
    /** What a name is, without delimiters. */
    public const string PATTERN = '^[A-Za-z0-9][A-Za-z0-9._-]{0,119}$';

    /** The most characters a name has. */
    public const int MAX_LENGTH = 120;

    /**
     * @param  string  $value  The name.
     * @param  bool  $onAgreement  Whether the document the path names it on must be signed.
     * @param  ?Document  $document  The document the path names it on, which says whose stewards write it; null for none.
     *
     * @throws \InvalidArgumentException When it is not a name {@see PATTERN} allows.
     */
    public function __construct(public string $value, public bool $onAgreement = false, public ?Document $document = null)
    {
        if (! self::isName($value)) {
            throw new \InvalidArgumentException('A document file\'s name is letters, digits, dots, hyphens and underscores.');
        }
    }

    /**
     * Whether a text is a name.
     *
     * @param  string  $text  The text, exactly as sent.
     */
    public static function isName(string $text): bool
    {
        return preg_match('/'.self::PATTERN.'/D', $text) === 1;
    }

    /**
     * Whether the document it is a name on must be signed.
     */
    #[\Override]
    public function mustBeSigned(): bool
    {
        return $this->onAgreement;
    }

    /**
     * The certifications whose stewards write the document the path names it on.
     *
     * @return list<object>
     */
    #[\Override]
    public function stewardCertifications(): array
    {
        return $this->document?->stewardCertifications() ?? [];
    }

    /**
     * The name without its last extension, which a download's type gives back.
     */
    public function stem(): string
    {
        $dot = strrpos($this->value, '.');

        return $dot === false || $dot === 0 ? $this->value : substr($this->value, 0, $dot);
    }
}
