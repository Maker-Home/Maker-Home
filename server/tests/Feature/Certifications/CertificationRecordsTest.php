<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Contracts\People\PersonMerger;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\CertificationActivity;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\Certifications\CertificationPermission;
use App\Models\People\Person;
use App\Services\Activity\ActivitySources;
use App\Services\Certifications\CertificationNotices;
use App\Services\Certifications\HolderOfCertificationHook;
use App\Support\Activity\ActivityLine;
use App\Support\Api\MergedBound;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use Database\Fixtures\Samples\CertificationSamples;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\Activity\ReadsUnderMirrors;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The certifications part's records (docs/design.md AUD-1, AUD-9, R51, MEM-14, ADM-2, NTF-1, CERT-6): the
 * three models declare every column's audit class and reference, and their tables have no default and no
 * foreign key that acts, and no second holding of one certification not revoked for one person; a merge
 * moves every holding and grant to the person kept, and where both held one, keeps the one that counts
 * longer and revokes the other; a person's activity holds each grant, renewal and revocation, newest
 * first, and goes on after a line, among lines at one moment too, without a skip; and the holder is told of a grant and a revocation, with the
 * certification's name and how long it is valid.
 */
final class CertificationRecordsTest extends CertificationsTestCase
{
    use ReadsUnderMirrors;

    public function test_the_models_declare_every_column_and_reference_and_their_tables_act_on_nothing(): void
    {
        $models = [Certification::class, CertificationHolding::class, CertificationGrant::class, CertificationPermission::class];
        foreach ($models as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings($models));
        foreach (['certifications', 'certification_holdings', 'certification_grants', 'certification_permissions'] as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(['certifications', 'certification_holdings', 'certification_grants', 'certification_permissions']));
    }

    public function test_the_database_holds_one_holding_not_revoked_of_a_certification_for_a_person(): void
    {
        $admin = $this->keeper();
        $person = $this->people->person();
        $id = $this->certification($admin['headers']);
        $this->grant($admin['headers'], $person, $id)->assertStatus(200);
        $certification = $this->stored(Certification::class)->where('public_id', $id)->sole();

        $this->expectException(UniqueConstraintViolationException::class);
        DB::transaction(static function () use ($person, $certification): void {
            (new CertificationHolding(['person_id' => $person->id, 'certification_id' => $certification->id, 'revoked_at' => null, 'revoked_by_person_id' => null, 'revocation_reason' => null]))->save();
        });
    }

    public function test_a_merge_moves_every_holding_and_keeps_the_one_that_counts_longer(): void
    {
        $admin = $this->keeper();
        $short = $this->certification($admin['headers'], ['validityDays' => 30, 'renewalOpensDays' => 5, 'renewableDaysAfterExpiry' => 5]);
        $only = $this->certification($admin['headers']);
        $kept = $this->people->person();
        $merged = $this->people->withSignIn();
        $keptsOld = (string) $this->grant($admin['headers'], $kept, $short)->assertStatus(200)->json('id');
        $this->travel(10)->days();
        // The person merged is an admin who granted their own holdings, so the grants name them too.
        $mergedAdmin = $this->keeper($merged);
        $mergedsNew = (string) $this->grant($mergedAdmin['headers'], $merged, $short)->assertStatus(200)->json('id');
        $mergedsOnly = (string) $this->grant($mergedAdmin['headers'], $merged, $only)->assertStatus(200)->json('id');
        $this->assertSame(2, $this->stored(CertificationGrant::class)->where('granted_by_person_id', $merged->id)->count());

        $result = $this->app->make(PersonMerger::class)->merge($kept, $merged, $merged);
        $this->assertInstanceOf(Person::class, $result, $result instanceof Person ? '' : $result->devMessage);

        $holding = fn (string $publicId): CertificationHolding => $this->stored(CertificationHolding::class)->where('public_id', $publicId)->sole();
        $this->assertSame([$kept->id, $kept->id, $kept->id], [$holding($keptsOld)->person_id, $holding($mergedsNew)->person_id, $holding($mergedsOnly)->person_id]);
        $this->assertNotNull($holding($keptsOld)->revoked_at, 'The kept person\'s holding ends sooner, so it is the one revoked.');
        $this->assertNull($holding($mergedsNew)->revoked_at);
        $this->assertNull($holding($mergedsOnly)->revoked_at);
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $merged->id)->count());
        $this->assertSame(0, $this->stored(CertificationGrant::class)->where('granted_by_person_id', $merged->id)->count());
        $this->assertSame(2, $this->stored(CertificationGrant::class)->where('granted_by_person_id', $kept->id)->count());
    }

    public function test_a_keys_merge_revokes_the_holding_that_counts_less_in_the_name_of_the_key(): void
    {
        $admin = $this->keeper();
        $id = $this->certification($admin['headers'], ['validityDays' => 30, 'renewalOpensDays' => 5, 'renewableDaysAfterExpiry' => 5]);
        $kept = $this->people->person();
        $merged = $this->people->person();
        $older = (string) $this->grant($admin['headers'], $kept, $id)->assertStatus(200)->json('id');
        $this->travel(10)->days();
        $admin = $this->keeper();
        $this->grant($admin['headers'], $merged, $id)->assertStatus(200);
        $made = KeysAlone::make($this->app, $this->people, [Permission::MembersPersonMerge, Permission::MembersPersonView]);

        $this->callOperation('POST', '/api/v1/people/'.$kept->public_id.'/merge', ['mergedPersonId' => $merged->public_id], $this->withTagOf('/api/v1/people/'.$kept->public_id, ['MH-Integration-Key' => $made->text->text()]))->assertStatus(200);

        $revoked = $this->stored(CertificationHolding::class)->where('public_id', $older)->sole();
        $this->assertNotNull($revoked->revoked_at);
        $this->assertSame([null, $made->key->id], [$revoked->revoked_by_person_id, $revoked->revoked_by_integration_key_id], 'The holding the merge revokes names the key.');
    }

    public function test_a_persons_activity_holds_each_grant_renewal_and_revocation_newest_first(): void
    {
        $admin = $this->keeper();
        $person = $this->people->person();
        $id = $this->certification($admin['headers'], ['validityDays' => 30, 'renewalOpensDays' => 10, 'renewalMethods' => ['grant']]);
        $first = $this->grant($admin['headers'], $person, $id)->assertStatus(200);
        $this->travel(25)->days();
        $admin = $this->keeper();
        $renewal = $this->grant($admin['headers'], $person, $id)->assertStatus(200);
        $this->travel(1)->days();
        $admin = $this->keeper();
        $this->callOperationFromRead('POST', '/api/v1/certificationHoldings/'.$first->json('id').'/revoke', ['reason' => 'Revoked for the activity.'], $admin['headers'])->assertStatus(200);
        $source = $this->app->make(ActivitySources::class)->sourceOf(ActivityType::Certification);

        $lines = $source->listLines($person, MergedBound::newest(), 10);

        $this->assertSame([CertificationActivity::Revoked, CertificationActivity::Renewed, CertificationActivity::Granted], array_map(static fn (ActivityLine $line): \BackedEnum => $line->what, $lines));
        $this->assertSame([$first->json('id'), $renewal->json('lastGrant.id'), $first->json('lastGrant.id')], array_map(static fn (ActivityLine $line): string => $line->recordId->value, $lines));
        $this->assertSame(['certificationId' => $id, 'certification' => (string) $first->json('certification.name'), 'method' => 'hand'], ApiTestCase::withoutTags($lines[2]->details));
        $after = $source->listLines($person, MergedBound::afterLine($lines[0]->at, $lines[0]->recordId->value), 1);
        $this->assertSame([$renewal->json('lastGrant.id')], array_map(static fn (ActivityLine $line): string => $line->recordId->value, $after));
        $this->assertSame([], $source->listLines($this->people->person(), MergedBound::newest(), 10));
        $this->assertStringNotContainsString('Revoked for the activity.', json_encode(array_map(static fn (ActivityLine $line): array => $line->details, $lines), JSON_THROW_ON_ERROR), 'A line never carries the reason.');
    }

    public function test_lines_at_one_moment_go_on_across_a_pages_edge_without_a_skip(): void
    {
        $admin = $this->keeper();
        $person = $this->people->person();
        $ids = [$this->certification($admin['headers']), $this->certification($admin['headers'])];
        $this->travelTo(now()->startOfSecond()->addMicroseconds(250000));
        $grants = array_map(fn (string $id): string => (string) $this->grant($admin['headers'], $person, $id)->assertStatus(200)->json('lastGrant.id'), $ids);
        usort($grants, static fn (string $one, string $other): int => strcmp($other, $one));
        $source = $this->app->make(ActivitySources::class)->sourceOf(ActivityType::Certification);

        $first = $source->listLines($person, MergedBound::newest(), 1);
        $after = $source->listLines($person, MergedBound::afterLine($first[0]->at, $first[0]->recordId->value), 1);

        $this->assertSame($grants, array_map(static fn (ActivityLine $line): string => $line->recordId->value, [...$first, ...$after]));

        $this->assertReadsUnderMirrors($source, $person);
    }

    public function test_the_holder_is_told_of_a_grant_and_a_revocation_with_the_certifications_name(): void
    {
        $admin = $this->keeper();
        $person = $this->people->person();
        $name = CertificationSamples::CERTIFICATIONS['laserCutter'][0].' '.$this->ids->next()->value;
        $id = $this->certification($admin['headers'], ['name' => $name, 'validityDays' => 180]);
        $holding = $this->grant($admin['headers'], $person, $id)->assertStatus(200);
        $forever = $this->grant($admin['headers'], $person, $this->certification($admin['headers']))->assertStatus(200);
        $catalogue = $this->app->make(NotificationCatalogue::class);
        $receivers = $this->app->make(HolderOfCertificationHook::class);

        $this->assertSame([CertificationNotices::GRANTED], array_map(static fn (NotificationEntry $entry): string => $entry->key, $catalogue->ofHook(HookName::CertificationGranted)));
        $this->assertSame([CertificationNotices::REVOKED], array_map(static fn (NotificationEntry $entry): string => $entry->key, $catalogue->ofHook(HookName::CertificationRevoked)));
        $granted = $catalogue->find(CertificationNotices::GRANTED);
        $this->assertNotNull($granted);
        $this->assertFalse($granted->canBeTurnedOff);
        $targets = $receivers->getTargets($granted, $this->hook(HookName::CertificationGranted, $person, (string) $holding->json('id')));
        $this->assertCount(1, $targets);
        $this->assertSame([$name, 'It is valid until '.$holding->json('validUntil').'.', $person->display_name], [$targets[0]->parameters['certification'], $targets[0]->parameters['validUntil'], $targets[0]->parameters['name']]);
        $this->assertSame('It does not expire.', $receivers->getTargets($granted, $this->hook(HookName::CertificationGranted, $person, (string) $forever->json('id')))[0]->parameters['validUntil']);
        $this->assertSame([], $receivers->getTargets($granted, $this->hook(HookName::CertificationGranted, $person, $this->ids->next()->value)), 'Nobody is told of a holding no longer there.');
    }

    /**
     * A hook of the part about a person's holding, as the outbox hands it to a listener.
     *
     * @param  HookName  $name  The hook.
     * @param  Person  $person  The holder.
     * @param  string  $holdingId  The holding's id.
     */
    private function hook(HookName $name, Person $person, string $holdingId): HookAnnouncement
    {
        return new HookAnnouncement($this->ids->next(), $name, HookAnnouncement::VERSION, new \DateTimeImmutable, ['personId' => $person->public_id, 'certificationHoldingId' => $holdingId], [], [], null, null, null);
    }
}
