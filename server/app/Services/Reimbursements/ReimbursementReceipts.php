<?php

declare(strict_types=1);

namespace App\Services\Reimbursements;

use App\Contracts\Capabilities\AccountingReceipt;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Files\StoredFileType;
use App\Models\Files\StoredFile;
use App\Models\Reimbursements\ReimbursementReceipt;
use App\Models\Reimbursements\ReimbursementRequest;
use App\Services\Files\StoredFiles;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileRefused;
use App\Support\Files\PictureMeasure;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;

/**
 * The pictures of a reimbursement request's receipt (docs/design.md PAY-74, SEC-17): kept through the stored
 * files under the purpose {@see PURPOSE}, whose files belong to their {@see ReimbursementReceipt} record, and
 * kept encrypted, since a receipt shows what the person bought and may show their name and the last digits of
 * their card. A receipt is a PNG, JPEG or WebP picture of at most five megabytes and 8,192 pixels on a side; its
 * type is decided from its bytes and its width and height are read from its own header ({@see PictureMeasure}).
 * A request has one to three. A receipt is never replaced or removed. It names no class of the person: it is
 * read with its request, by whoever may read the request.
 */
final readonly class ReimbursementReceipts
{
    /** The purpose of the stored files a receipt is kept under. */
    public const string PURPOSE = 'reimbursementReceipt';

    /** The most receipts a request takes. */
    public const int MOST = 3;

    /** The largest receipt taken: five megabytes. */
    public const int MAX_BYTES = 5 * 1024 * 1024;

    /** The widest and the tallest receipt taken, in pixels, as its header gives it. */
    public const int MAX_PIXELS = 8_192;

    /**
     * @param  StoredFiles  $files  Keeps and gives the receipts.
     */
    public function __construct(private StoredFiles $files) {}

    /**
     * The purpose a receipt is kept under, which the part declares once: encrypted, and read by the request's
     * own permission, so no class of the person.
     */
    public static function purpose(): FilePurpose
    {
        return new FilePurpose(self::PURPOSE, ReimbursementReceipt::class, [StoredFileType::Png, StoredFileType::Jpeg, StoredFileType::Webp], self::MAX_BYTES, true);
    }

    /**
     * The width and height of a receipt, read from its header before anything is kept.
     *
     * @param  \SplFileObject  $receipt  The picture, read from its start.
     * @return array{0: int, 1: int}|FileRefused|null Its width and height; refused for its type, its size or its width and height; null for one empty, which keeping refuses.
     */
    public function measure(\SplFileObject $receipt): array|FileRefused|null
    {
        return new PictureMeasure(self::MAX_BYTES, self::MAX_PIXELS, self::MAX_PIXELS)->of($receipt);
    }

    /**
     * Keep a receipt of a request, inside the caller's transaction: its record, then its file.
     *
     * @param  ReimbursementRequest  $request  The request, saved in the same transaction.
     * @param  int  $position  Its place, from nought.
     * @param  array{0: int, 1: int}  $size  Its width and height, as {@see measure()} read them.
     * @param  \SplFileObject  $receipt  The picture.
     * @return ReimbursementReceipt|FileRefused|Refusal The receipt; refused as the stored files refuse a file, or
     *                                                  `unavailable` when no storage plugin can take it now. The
     *                                                  caller undoes its transaction.
     */
    public function keep(ReimbursementRequest $request, int $position, array $size, \SplFileObject $receipt): ReimbursementReceipt|FileRefused|Refusal
    {
        $record = new ReimbursementReceipt(['reimbursement_request_id' => $request->id, 'position' => $position, 'width' => $size[0], 'height' => $size[1]]);
        $record->save();
        $kept = $this->files->keep(self::PURPOSE, $record, $receipt);

        return $kept instanceof StoredFile ? $record : $kept;
    }

    /**
     * The receipts of some requests, each request's in their order, read in one statement.
     *
     * @param  list<int>  $requestKeys  The requests' row keys.
     * @return array<int, list<ReimbursementReceipt>> By the request's row key; a request with none is left out.
     */
    public function of(array $requestKeys): array
    {
        if ($requestKeys === []) {
            return [];
        }
        $found = [];
        foreach (ReimbursementReceipt::query()->whereIn('reimbursement_request_id', $requestKeys)->orderBy('reimbursement_request_id')->orderBy('position')->get()->all() as $receipt) {
            $found[$receipt->reimbursement_request_id][] = $receipt;
        }

        return $found;
    }

    /**
     * A receipt of a request by its id, or null where the request has no such receipt.
     *
     * @param  ReimbursementRequest  $request  The request.
     * @param  string  $publicId  The receipt's id.
     */
    public function find(ReimbursementRequest $request, string $publicId): ?ReimbursementReceipt
    {
        return ReimbursementReceipt::query()->where('reimbursement_request_id', $request->id)->where('public_id', $publicId)->first();
    }

    /**
     * A receipt as an answer: the file, decrypted, with the stored files' own headers.
     *
     * @param  ReimbursementReceipt  $receipt  The receipt.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where its file is gone; `unavailable`
     *                                    when the plugin that keeps it cannot give it now.
     */
    public function download(ReimbursementReceipt $receipt): StoredFileDownload|Refusal
    {
        $files = $this->files->of(self::PURPOSE, $receipt);
        if ($files === []) {
            return StandardRefusals::notFound();
        }

        return $this->files->download(self::PURPOSE, $receipt, $files[0]->public_id, 'receipt');
    }

    /**
     * A request's receipt pictures, decrypted in memory for the books alone (docs/design.md QBO-3, SEC-17):
     * never written to disk.
     *
     * @param  ReimbursementRequest  $request  The request.
     * @return list<AccountingReceipt>|Refusal A refusal with code `unavailable` when the plugin that keeps one
     *                                         cannot give it now; a receipt whose file is gone is left out.
     */
    public function contentsOf(ReimbursementRequest $request): array|Refusal
    {
        $receipts = [];
        foreach ($this->of([$request->id])[$request->id] ?? [] as $receipt) {
            $files = $this->files->of(self::PURPOSE, $receipt);
            if ($files === []) {
                continue;
            }
            $opened = $this->files->open(self::PURPOSE, $receipt, $files[0]->public_id);
            if ($opened instanceof Refusal) {
                if ($opened->code === RefusalCode::NotFound) {
                    continue;
                }

                return $opened;
            }
            $receipts[] = new AccountingReceipt('receipt-'.($receipt->position + 1).'.'.$opened->type->extension(), $opened->type->mediaType(), $opened->contents());
        }

        return $receipts;
    }
}
