<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Illuminate\Database\Connection;
use Tests\Support\Api\SampleRecord;
use Tests\Support\Api\SampleRepository;

/**
 * Change a sample's name. The name `refuse` is refused with a declared code, and `undeclared` with a
 * code the operation does not declare; `fail` throws. Each run counts, and so does each commit.
 */
final readonly class ChangeSample
{
    /**
     * @param  SampleRepository  $repository  The samples.
     * @param  Connection  $database  The database.
     */
    public function __construct(
        private SampleRepository $repository,
        private Connection $database,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeSampleRequest  $request  The input.
     * @param  SampleRecord  $sampleId  The sample.
     *
     * @throws \RuntimeException For the name `fail`.
     */
    public function __invoke(ChangeSampleRequest $request, SampleRecord $sampleId): SampleChange|Refusal
    {
        $this->repository->runs++;
        $repository = $this->repository;
        $this->database->afterCommit(static function () use ($repository): void {
            $repository->committed++;
        });
        $name = $request->name();
        if ($name === 'fail') {
            throw new \RuntimeException('The sample failed on purpose.');
        }
        if ($name === 'refuse' || $name === 'undeclared') {
            return new Refusal($name === 'refuse' ? RefusalCode::InChargeElsewhere : RefusalCode::SameRecord, 'No.', 'Refused on purpose.');
        }
        $changed = $this->repository->add(new SampleRecord($sampleId->id, $name, $sampleId->dateOfBirth));

        return new SampleChange(SampleResource::of($changed), $this->repository->runs, $this->database->transactionLevel());
    }
}
