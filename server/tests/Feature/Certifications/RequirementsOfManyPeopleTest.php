<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Models\Agreements\AgreementSignature;
use App\Models\Certifications\Certification;
use App\Models\Documents\Document;
use App\Models\IdentityChecks\IdentityCheck;
use App\Models\People\Person;
use App\Services\AccessCards\AccessCards;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Certifications\CertificationRequirements;
use App\Services\Documents\DocumentRepository;
use App\Services\IdentityChecks\IdentityChecks;
use App\Support\ActedBy;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Refusal;
use App\Support\Requirements\JoinedRequirement;
use Database\Fixtures\AccessCardFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\Agreements\TestAgreements;

/**
 * Which requirements of a certification each of several people does not meet, asked of them all at once
 * (docs/design.md CERT-15), as the grant paths will ask it: each person judged by their own records, in the same
 * number of statements as one person costs. A person loaded with only a few columns is judged by their whole
 * record, their date of birth included, never as an adult for want of it. The clock stands still.
 */
final class RequirementsOfManyPeopleTest extends CertificationsTestCase
{
    private TestAgreements $agreements;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->agreements = $this->app->make(TestAgreements::class);
    }

    public function test_three_people_asked_at_once_each_get_their_own_answer_in_the_statements_of_one(): void
    {
        $admin = $this->keeper();
        $agreement = $this->agreements->create('Agreement '.$this->ids->next()->value, 'The text.');
        $id = $this->certification($admin['headers'], ['requirements' => [['type' => 'agreement', 'documentId' => $agreement->public_id], ['type' => 'identityCheck'], ['type' => 'credential', 'accepts' => 'accessCard']]]);
        $certification = $this->stored(Certification::class)->where('public_id', $id)->sole();
        $cards = $this->app->make(AccessCardFixture::class);
        $all = $this->people->person();
        $unsigned = $this->people->person();
        $unchecked = $this->people->person();
        foreach ([$all, $unchecked] as $person) {
            $this->sign($agreement, $person);
        }
        foreach ([$all, $unsigned] as $person) {
            $this->check($person, $admin['person']);
        }
        $cards->assign($all);
        $cards->assign($unsigned);
        $this->app->make(AccessCards::class)->unassign($cards->assign($unchecked));
        $requirements = $this->app->make(CertificationRequirements::class);
        $now = now()->toDateTimeImmutable();
        $requirements->unmet([$all], [$certification], $now);

        $one = $this->statements(static fn (): array => $requirements->unmet([$all], [$certification], $now));
        $unmet = [];
        $three = $this->statements(static function () use ($requirements, $all, $unsigned, $unchecked, $certification, $now, &$unmet): void {
            $unmet = $requirements->unmet([$all, $unsigned, $unchecked], [$certification], $now);
        });

        $this->assertSame([
            $unsigned->id => [$certification->id => ['agreement']],
            $unchecked->id => [$certification->id => ['identityCheck', 'credential']],
        ], array_map(static fn (array $byCertification): array => array_map(static fn (array $list): array => array_map(static fn (JoinedRequirement $joined): string => $joined->requirement->type->value, $list), $byCertification), $unmet));
        $this->assertSame($one, $three, 'Three people cost what one does.');
    }

    public function test_a_minor_loaded_with_a_few_columns_is_judged_as_a_minor(): void
    {
        $admin = $this->keeper();
        $agreement = $this->agreements->create('Agreement '.$this->ids->next()->value, 'The text.');
        $id = $this->certification($admin['headers'], ['requirements' => [['type' => 'agreement', 'documentId' => $agreement->public_id]]]);
        $certification = $this->stored(Certification::class)->where('public_id', $id)->sole();
        ['minor' => $minor] = $this->people->guardianAndMinor(15);
        $this->sign($agreement, $minor);
        $few = $this->stored(Person::class)->select(['id', 'public_id'])->whereKey($minor->id)->sole();

        $unmet = $this->app->make(CertificationRequirements::class)->unmet([$few], [$certification], now()->toDateTimeImmutable());

        $this->assertCount(1, $unmet[$minor->id][$certification->id] ?? [], 'Their own signature alone does not meet it.');
    }

    /**
     * Sign an agreement's current version for oneself, as the agreements part records it.
     *
     * @param  Document  $agreement  The agreement.
     * @param  Person  $person  Who signs.
     */
    private function sign(Document $agreement, Person $person): void
    {
        $version = $this->app->make(DocumentRepository::class)->current($agreement);
        $signed = DB::transaction(fn (): AgreementSignature|Refusal => $this->app->make(AgreementSignatures::class)->recordSignature(new RecordSignatureRequest($version, $person, 'Signed Name', AgreementSigningPlace::Portal, null)));
        $this->assertInstanceOf(AgreementSignature::class, $signed);
    }

    /**
     * Record an ID check of a person.
     *
     * @param  Person  $person  The person checked.
     * @param  Person  $by  Who checked it.
     */
    private function check(Person $person, Person $by): void
    {
        $this->assertInstanceOf(IdentityCheck::class, $this->app->make(IdentityChecks::class)->record($person, IdentityDocumentType::DrivingLicense, ActedBy::person($by)));
    }

    /**
     * How many statements reach the database while something runs.
     *
     * @param  \Closure(): mixed  $run  What runs.
     */
    private function statements(\Closure $run): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $run();

        return $count;
    }
}
