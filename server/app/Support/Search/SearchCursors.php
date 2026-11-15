<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;

/**
 * The cursors of a search's lines (docs/design.md ADM-13, API-5, SEC-10): a cursor holds the group, a
 * digest of the words searched and the place in the engine's order the next page starts from, sealed with
 * the keyring under a derived key of its own and written in URL-safe base64. It means nothing to a client.
 * A cursor that was changed, made for another group or for other words is opened as nothing, and the
 * search refuses it as malformed. It never holds the words themselves.
 */
final readonly class SearchCursors
{
    /** The derived key that seals them. */
    public const string PURPOSE_NAME = 'searchCursor';

    /**
     * @param  Keyring  $keyring  Seals and opens them.
     */
    public function __construct(private Keyring $keyring) {}

    /**
     * The cursor of the page that starts at a place.
     *
     * @param  SearchGroup  $group  The group the lines are of.
     * @param  string  $words  The words searched, as given.
     * @param  int  $offset  The place in the engine's order the page starts from, from 1.
     */
    public function seal(SearchGroup $group, string $words, int $offset): string
    {
        $plain = json_encode(['g' => $group->value, 'w' => self::wordsDigest($words), 'o' => $offset], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($this->keyring->encrypt($this->purpose(), $plain)), '+/', '-_'), '=');
    }

    /**
     * The place a cursor starts from, where it was sealed here for this group and these words.
     *
     * @param  string  $sealed  The cursor as sent.
     * @param  SearchGroup  $group  The group asked for.
     * @param  string  $words  The words searched now.
     * @return ?int Null when it was not sealed here, was changed, or is of another group or other words.
     */
    public function open(string $sealed, SearchGroup $group, string $words): ?int
    {
        $stored = base64_decode(strtr($sealed, '-_', '+/'), true);
        if ($stored === false || ! $this->keyring->isEncrypted($stored)) {
            return null;
        }
        try {
            $plain = $this->keyring->decrypt($this->purpose(), $stored);
        } catch (\RuntimeException) {
            // An unreadable value among them, as one sealed under a retired key.
            return null;
        }
        $fields = json_decode($plain, true);
        if (! is_array($fields) || ($fields['g'] ?? null) !== $group->value || ($fields['w'] ?? null) !== self::wordsDigest($words) || ! is_int($fields['o'] ?? null) || $fields['o'] < 1) {
            return null;
        }

        return $fields['o'];
    }

    /**
     * A digest of the words, so a cursor goes on only with the words it was given for.
     *
     * @param  string  $words  The words.
     */
    private static function wordsDigest(string $words): string
    {
        return substr(hash('sha256', $words), 0, 32);
    }

    /**
     * The key purpose of the cursors.
     */
    private function purpose(): KeyPurpose
    {
        return new KeyPurpose(self::PURPOSE_NAME, 1);
    }
}
