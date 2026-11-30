<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Certifications\GrantMethod;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Hardware\Hardware;
use App\Models\People\Person;
use App\Services\Access\PlaceRequirements;
use App\Services\Areas\Areas;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Hardware\HardwareService;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationFacts;
use App\Support\Refusal;

/**
 * The sample doors that take the access card (docs/design.md section 2.1, ACC-7): a door reader at each
 * area {@see SampleSetWords::DOORS} names, the building's main entrance, the wood shop's rear door and the
 * machine shop's own door. Each is added by the sample admin as hardware of the reader's type, located at
 * its area, reading the access card alone, as a card reader does, and not set up: a reader is set up on
 * its own device with a key an admin makes for it then (HW-4), so no key of a sample door is made. One
 * door more has a legacy reader ({@see SampleSetWords::LEGACY_DOORS}, SEC-68), added the same way and not
 * set up, so plain HTTP for legacy hardware stays off.
 *
 * The machine shop's door requires a certification granted by hand, by a steward or an admin, and by no
 * course ({@see SampleSetWords::MACHINE_SHOP_ACCESS}), beside the metal lathe that the lathe course grants
 * on completion. Where it is not there yet, it is made, managed from the machine shop, the machine shop is
 * set to require it, and the first few adults of the roster who hold the orientation today are granted
 * it, so the door opens for some members and refuses the rest.
 *
 * All of it is made at the real now, after the walk, so a set loaded before the doors gains them. A door
 * is found by its name among the readers, retired or not, and the certification by its name: what is
 * there is left as it is, so a second load adds nothing.
 */
final readonly class DoorSamples implements SampleChapter
{
    /** How many sample members are granted the machine shop's certification. */
    public const int MACHINE_SHOP_HOLDERS = 3;

    /** The note of each sample grant of the machine shop's certification. */
    private const string NOTE = 'Walked through the machine shop with its steward.';

    /**
     * @param  SampleAreas  $sampleAreas  Finds each sample area by its name, wherever it now stands.
     * @param  Areas  $areas  Takes a sample area for update.
     * @param  HardwareService  $hardware  Adds the door readers.
     * @param  Certifications  $certifications  Finds and makes the machine shop's certification, and the orientation.
     * @param  PlaceRequirements  $requirements  Puts it on the machine shop.
     * @param  CertificationHoldings  $holdings  Who holds the orientation, and grants the machine shop's certification.
     * @param  SampleRequirements  $sampleRequirements  Gives a person what the machine shop's certification asks before it is granted.
     */
    public function __construct(
        private SampleAreas $sampleAreas,
        private Areas $areas,
        private HardwareService $hardware,
        private Certifications $certifications,
        private PlaceRequirements $requirements,
        private CertificationHoldings $holdings,
        private SampleRequirements $sampleRequirements,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'doors';
    }

    /**
     * What the chapter holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'doors that take the access card';
    }

    /**
     * The chapter makes nothing at the walk's start.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * The chapter does nothing through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Make the machine shop's certification with its requirement and holders, and each door reader, where
     * it is not there yet.
     *
     * @param  SampleContext  $context  The load.
     *
     * @throws \LogicException When a sample area is not there, or a service refuses, which the samples never ask.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $admin = $context->admin();

        return $this->machineShop($context, $admin) + $this->doors($admin);
    }

    /**
     * Make the machine shop's certification, managed from the machine shop, set the machine shop to
     * require it, and grant it to the first few adults who hold the orientation, where it is not there.
     *
     * @param  SampleContext  $context  The load, whose people are granted it.
     * @param  Person  $admin  The sample admin, who grants it.
     * @return int How many records were made.
     */
    private function machineShop(SampleContext $context, Person $admin): int
    {
        [$name, $description] = SampleSetWords::MACHINE_SHOP_ACCESS;
        if ($this->certifications->named($name) !== null) {
            return 0;
        }
        $shop = $this->area(SampleSetWords::EVENT_AREAS['machineShop']);
        $certification = $this->certifications->create(new CertificationFacts($name, $description, $shop, null, 60, 90, [], null, null, true));
        self::accepted($this->requirements->setForArea($shop, [['certificationId' => $certification->public_id, 'required' => true]]));

        return 2 + $this->grant($context, $admin, $certification);
    }

    /**
     * Grant the machine shop's certification to the first adults of the roster, those on record longest
     * first, who hold the orientation today, each given first what its joined list asks that they lack: the
     * shop marks it as required, so it asks what the site lists ({@see SampleRequirements}).
     *
     * @param  SampleContext  $context  The load, whose people are granted it.
     * @param  Person  $admin  The sample admin, who grants it.
     * @param  Certification  $certification  The machine shop's certification, just made.
     * @return int How many were granted.
     */
    private function grant(SampleContext $context, Person $admin, Certification $certification): int
    {
        $orientation = $this->certifications->named(CertificationSamples::CERTIFICATIONS['orientation'][0]);
        if ($orientation === null) {
            return 0;
        }
        $adults = array_values(array_filter(SampleRoster::of($context->size), static fn (SamplePerson $sample): bool => $sample->age >= 18));
        usort($adults, static fn (SamplePerson $one, SamplePerson $other): int => [$one->joins, $one->number] <=> [$other->joins, $other->number]);
        $locked = $this->certifications->inUseForUpdate($certification->public_id) ?? throw new \LogicException('The machine shop certification is not in use.');
        $granted = 0;
        foreach ($adults as $sample) {
            $person = $context->people[$sample->number] ?? null;
            if (! $person instanceof Person || $this->holdings->countingOf($person, [$orientation->id]) === [] || $this->sampleRequirements->before($person, [$locked], $admin) === null) {
                continue;
            }
            self::accepted($this->holdings->grant($person, $locked, GrantMethod::Hand, ActedBy::person($admin), self::NOTE));
            if (++$granted === self::MACHINE_SHOP_HOLDERS) {
                break;
            }
        }

        return $granted;
    }

    /**
     * Add each door reader, and each legacy reader, located at its area and reading the access card, where
     * none of its type and name is there, retired or not.
     *
     * @param  Person  $admin  The sample admin, who adds them.
     * @return int How many were added.
     */
    private function doors(Person $admin): int
    {
        $added = 0;
        foreach ([[HardwareType::Reader, SampleSetWords::DOORS], [HardwareType::LegacyReader, SampleSetWords::LEGACY_DOORS]] as [$type, $doors]) {
            foreach ($doors as $areaName => $name) {
                if ((new Hardware)->newQuery()->where('type', $type->value)->where('name', $name)->exists()) {
                    continue;
                }
                self::accepted($this->hardware->add($name, $type, ActedBy::person($admin), $this->area($areaName), [AccessCredentialType::AccessCard]));
                $added++;
            }
        }

        return $added;
    }

    /**
     * A sample area by its name, taken for update.
     *
     * @param  string  $name  Its name.
     *
     * @throws \LogicException When it is not there or not in use.
     */
    private function area(string $name): Area
    {
        $area = $this->sampleAreas->named($name) ?? throw new \LogicException("No sample area {$name}.");

        return $this->areas->inUseForUpdate($area->public_id) ?? throw new \LogicException("The sample area {$name} is not in use.");
    }

    /**
     * Stop at a refusal the samples never meet.
     *
     * @template TAnswer of object
     *
     * @param  TAnswer|Refusal  $answer  What a service answered.
     * @return TAnswer
     *
     * @throws \LogicException When it refused.
     */
    private static function accepted(object $answer): object
    {
        if ($answer instanceof Refusal) {
            throw new \LogicException("A sample door was refused: {$answer->devMessage}");
        }

        return $answer;
    }
}
