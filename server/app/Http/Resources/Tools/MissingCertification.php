<?php

declare(strict_types=1);

namespace App\Http\Resources\Tools;

use App\Enums\Access\AccessReason;
use App\Http\Resources\Reference;
use App\Support\Access\CertificationShortfall;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * One thing the caller lacks of what a tool asks for, by certification (CERT-10, ACC-3,
 * P11): a certification not held or expired, or none held of those an area on the way has attached, with
 * a sentence that says what to do.
 */
#[Example(['reason' => 'certificationMissing', 'message' => 'You need the CNC router certification. Sign up for CNC router basics on the calendar.'])]
final readonly class MissingCertification
{
    /**
     * @param  AccessReason  $reason  `certificationMissing` or `certificationExpired`.
     * @param  string  $message  What lacks and what to do about it, one or two sentences.
     * @param  list<Reference>  $certifications  The certification lacking; or, where any of an area's would do, those, by name, at most 25.
     * @param  ?Reference  $area  The area that asks: the one that marks the certification as required, or whose certifications none is held of; null for one the tool lists.
     * @param  ?Reference  $program  The program that would get it: the one that grants it for one not held, the refresher for one expired; null for none, and where any of an area's would do.
     */
    public function __construct(
        public AccessReason $reason,
        public string $message,
        #[References('certification')] public array $certifications,
        #[References('area')] public ?Reference $area,
        #[References('program')] public ?Reference $program,
    ) {}

    /**
     * The answer for what lacks.
     *
     * @param  CertificationShortfall  $shortfall  What the decider found lacking.
     */
    public static function of(CertificationShortfall $shortfall): self
    {
        $certification = $shortfall->certification;
        if ($certification === null) {
            $name = $shortfall->area->name ?? '';

            return new self($shortfall->reason, "To come into {$name} you need one of the certifications used there.", array_map(Reference::of(...), $shortfall->choices), Reference::ofAny($shortfall->area), null);
        }
        $expired = $shortfall->reason === AccessReason::CertificationExpired;
        $program = $expired ? $certification->refresherProgram : $certification->program;
        $message = $expired ? "Your {$certification->name} certification has expired." : "You need the {$certification->name} certification.";
        $message .= $program === null ? ($expired ? ' Renew it to use this.' : ' Ask an admin how to get it.') : " Take {$program->name} to ".($expired ? 'renew it.' : 'get it.');

        return new self($shortfall->reason, $message, [Reference::of($certification)], Reference::ofAny($shortfall->area), Reference::ofAny($program));
    }
}
