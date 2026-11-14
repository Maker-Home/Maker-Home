<?php

declare(strict_types=1);

namespace App\Support\Files;

use App\Enums\Files\StoredFileType;

/**
 * Takes a file in for its purpose (docs/design.md SEC-17): reads it once from its start, decides its type
 * from its bytes, holds it to its purpose's largest size, takes its fingerprint, and writes it in the
 * form it is kept in, encrypted under its own key where its purpose asks, so nothing of such a file
 * reaches a disk unencrypted. Before it is read here it was a request's body, which the web server and
 * PHP write to their temporary folders; in every compose file those folders are memory
 * (dev/phpFpmRequestTemp.conf), so the claim holds from the request on, and not only from here.
 *
 * Its type is the first of its purpose's types its bytes are: a binary type by the bytes it begins with,
 * a text type only once every byte has been read as UTF-8 text with no control character but tab, line
 * feed, form feed and carriage return. What it is called, and what its sender says it is, are never
 * read. A file is refused the moment it passes its purpose's largest size, so a file larger than its
 * purpose takes is never read whole.
 */
final readonly class FileIntake
{
    /** How many bytes are read at a time. */
    private const int CHUNK_BYTES = 65536;

    /** A control character no text file holds. */
    private const string CONTROL = '/[\x00-\x08\x0B\x0E-\x1F\x7F]/';

    /**
     * Take a file in.
     *
     * @param  \SplFileObject  $content  The file, read from its start.
     * @param  FilePurpose  $purpose  What it is for.
     * @param  ?string  $key  Its own key, when its purpose keeps it encrypted.
     * @param  \SplFileObject  $out  An empty file it is written to, in the form it is kept in.
     * @return TakenFile|FileRefused Refused for its type, its size or as empty; what was written is then
     *                               the caller's to remove.
     *
     * @throws \RuntimeException When the file cannot be read or written.
     */
    public static function take(\SplFileObject $content, FilePurpose $purpose, #[\SensitiveParameter] ?string $key, \SplFileObject $out): TakenFile|FileRefused
    {
        $encrypter = $key === null ? null : new EncryptedFileWriter($out, $key);
        $digest = hash_init('sha256');
        $size = 0;
        $head = '';
        $type = null;
        $text = array_filter($purpose->types, static fn (StoredFileType $candidate): bool => $candidate->isText()) === [] ? null : '';
        $content->rewind();
        while (! $content->eof()) {
            $chunk = $content->fread(self::CHUNK_BYTES);
            if ($chunk === false) {
                throw new \RuntimeException('The file sent could not be read.');
            }
            if ($chunk === '') {
                continue;
            }
            $size += strlen($chunk);
            if ($size > $purpose->maxBytes) {
                return FileRefused::tooLarge($purpose);
            }
            if ($type === null && strlen($head) < StoredFileType::HEAD_BYTES) {
                $head .= substr($chunk, 0, StoredFileType::HEAD_BYTES - strlen($head));
                if (strlen($head) === StoredFileType::HEAD_BYTES) {
                    $type = self::binaryType($purpose, $head);
                }
            }
            if ($type === null && $text !== null) {
                $text = self::textCarry($text.$chunk);
            }
            hash_update($digest, $chunk);
            if ($encrypter !== null) {
                $encrypter->write($chunk);
            } elseif ($out->fwrite($chunk) !== strlen($chunk)) {
                throw new \RuntimeException('The file could not be written to the temporary folder: it may be full.');
            }
        }
        if ($size === 0) {
            return FileRefused::empty();
        }
        $type ??= self::binaryType($purpose, $head);
        if ($type === null && $text === '') {
            foreach ($purpose->types as $candidate) {
                if ($candidate->isText()) {
                    $type = $candidate;
                    break;
                }
            }
        }
        if ($type === null) {
            return FileRefused::typeNotTaken($purpose);
        }
        if ($encrypter !== null) {
            $kept = $encrypter->finish();
        } elseif ($out->fflush()) {
            $kept = ['sizeBytes' => $size, 'sha256' => null];
        } else {
            throw new \RuntimeException('The file could not be written to the temporary folder: it may be full.');
        }
        $sha256 = hash_final($digest);

        return new TakenFile($type, $size, $sha256, $kept['sizeBytes'], $kept['sha256'] ?? $sha256);
    }

    /**
     * The first binary type of the purpose a file's first bytes are, if any.
     *
     * @param  FilePurpose  $purpose  The purpose.
     * @param  string  $head  The file's first bytes.
     */
    private static function binaryType(FilePurpose $purpose, string $head): ?StoredFileType
    {
        foreach ($purpose->types as $candidate) {
            if (! $candidate->isText() && $candidate->beginsLike($head)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * What is left of text read so far once its whole characters are checked: the bytes of a character
     * the next chunk ends, or null as soon as it is not text.
     *
     * @param  ?string  $text  The bytes left from before and the chunk read now.
     */
    private static function textCarry(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        for ($cut = 0; $cut <= 3 && $cut < strlen($text) + 1; $cut++) {
            $whole = substr($text, 0, strlen($text) - $cut);
            if (mb_check_encoding($whole, 'UTF-8')) {
                return preg_match(self::CONTROL, $whole) === 1 ? null : substr($text, strlen($text) - $cut);
            }
        }

        return null;
    }
}
