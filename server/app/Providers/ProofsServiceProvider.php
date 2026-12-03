<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordAnswer;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\People\PersonInclude;
use App\Http\Controllers\Api\Proofs\ListPersonProofs;
use App\Http\Controllers\Api\Proofs\ReadProofType;
use App\Http\Resources\People\Proof as ProofAnswer;
use App\Http\Resources\People\ProofType as ProofTypeAnswer;
use App\Jobs\People\AnnounceExpiringProofs;
use App\Models\People\Proof;
use App\Models\People\ProofType;
use App\Services\Includes\RecordIncludes;
use App\Services\People\PersonProofsInclude;
use App\Services\People\ProofNotices;
use App\Services\People\ProofPathResolver;
use App\Services\People\ProofReferenceHolder;
use App\Services\People\ProofTypePathResolver;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Support\Api\LockedRowAnswer;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The proofs for a lower price (docs/design.md MEM-23, PAY-17, MEM-14): the types of proof the
 * organization names, and the record that a person showed one, until the day it runs out, which a
 * discount limited to its holders reads.
 *
 * It resolves `proofTypeId` and `proofId` in a path, adds the include `proofs` to a person's read,
 * registers its holder of references to people, so a merge moves the proofs that name a person, and
 * declares and schedules the notice before a proof runs out. Its setting is the people part's.
 */
final class ProofsServiceProvider extends ServiceProvider
{
    /**
     * Add the resolvers, the include, the holder, the notice and its daily job.
     */
    public function boot(): void
    {
        $paths = $this->app->make(PathRecords::class);
        $paths->register('proofTypeId', fn (): PathRecordResolver => $this->app->make(ProofTypePathResolver::class));
        $paths->register('proofId', fn (): PathRecordResolver => $this->app->make(ProofPathResolver::class));
        $paths->registerAnswer('proofTypeId', fn (): PathRecordAnswer => new LockedRowAnswer($this->app->make(ReadPermission::class), 'proofTypeId', ProofType::class, ReadProofType::class, static fn (ProofType $type): ProofTypeAnswer => ProofTypeAnswer::of($type)));
        $paths->registerAnswer('proofId', fn (): PathRecordAnswer => new LockedRowAnswer($this->app->make(ReadPermission::class), 'proofId', Proof::class, ListPersonProofs::class, fn (Proof $proof): ?ProofAnswer => $this->app->make(PersonProofsInclude::class)->answerOf($proof)));
        $this->app->make(RecordIncludes::class)->add(PersonInclude::Proofs, fn (): RecordInclude => $this->app->make(PersonProofsInclude::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ProofReferenceHolder::class));

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (ProofNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
        $this->app->make(SchedulableJobs::class)->register(AnnounceExpiringProofs::class);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->job(AnnounceExpiringProofs::class)->name(AnnounceExpiringProofs::key())->daily()
                ->timezone($this->app->make(ScheduledJobEvents::class)->organizationTimeZone());
        });
    }
}
