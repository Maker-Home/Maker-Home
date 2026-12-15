{{--
    A certification's own fields, on its page and on a new one's (admin.certifications.show, CERT-1, CERT-6):
    the name, the description, its area, drawn as the tree of $areas, how many days a period lasts, left
    empty for one that never expires, the ways it renews, each program-related way with a hint naming the
    program that renews by it, how many days before its end renewal opens and how many after its end it can
    still be renewed, read only Granted by and Refreshed by, the programs that grant and refresh it, each a
    link to the program's page, which is where they are set, and whether people are removed from the
    program's channel when it expires or is revoked. The form asks only what fits (<x-fits>): the ways, the
    days and Refreshed by only while Valid for holds a figure, the days only while a way is ticked, and a
    way's hint and Refreshed by only while that way is ticked; a field hidden keeps what it holds and is
    sent as drawn.
    Where $areas is null the choice is drawn disabled with what the certification holds now and, as its
    hint, the refusal of the list in $areasRefused, or else the kit's sentence, and is not sent.
    $certification is null for a new one. $typed says the form is drawn again with what was typed. Each
    field is named as App\Http\Controllers\Admin\Certifications\CertificationInput reads it; on an existing
    certification the validity it was drawn with stands beside it.
--}}
@use('App\ApiClient\RenewalMethod')
@use('App\Http\Controllers\Admin\Certifications\CertificationInput')
@use('App\Support\Admin\CertificationWords')
@php
    $areaChosen = (string) ($typed ? old('areaId', '') : ($certification?->area?->id ?? ''));
    $methodsChosen = $typed
        ? array_map('strval', (array) old('renewalMethods', []))
        : array_map(static fn (RenewalMethod|string $method): string => $method instanceof RenewalMethod ? $method->value : $method, $certification?->renewalMethods ?? []);
    $removesFromChannel = $typed ? old('removesFromProgramChannel') === '1' : ($certification?->removesFromProgramChannel ?? false);
    $drawnValidity = $certification === null || $certification->validityDays === null ? '' : (string) $certification->validityDays;
    $validityTyped = $typed ? (string) old('validityDays', '') : $drawnValidity;
    $areasOff = $areas === null ? ($areasRefused?->message ?? \App\Support\Kit\NoPermission::WORDS) : null;
    // The days of renewal are asked while any way of renewal is ticked.
    $everyMethod = implode(' ', array_map(static fn (RenewalMethod $method): string => $method->value, RenewalMethod::cases()));
    $methodHints = [
        RenewalMethod::RefresherProgram->value => CertificationWords::renewedBy($certification, RenewalMethod::RefresherProgram),
        RenewalMethod::Program->value => CertificationWords::renewedBy($certification, RenewalMethod::Program),
    ];
@endphp
<div data-testid="certificationFields">
    @if ($certification !== null)
        <input type="hidden" name="{{ CertificationInput::DRAWN_VALIDITY }}" value="{{ $drawnValidity }}">
    @endif
    <x-field :form="$form" :faults="$faults" field="name" label="Name" width="long" :value="$certification?->name" required autocomplete="off" hint="Name it the way people here call it, such as Laser engraver or Orientation." />
    <x-field :form="$form" :faults="$faults" field="description" label="Description" type="textarea" :value="$certification?->description" hint="What it covers, as plain text." />
    @if ($areas !== null)
        <input type="hidden" name="{{ CertificationInput::AREA_DRAWN }}" value="1">
    @endif
    <x-field :form="$form" :faults="$faults" field="areaId" id="certificationArea" label="Area" type="select" :disabled="$areas === null" :hint="$areasOff ?? 'The area it belongs to. That area\'s steward can grant and revoke it. What it opens is set on each tool and area.'" testid="certificationArea">
        @if ($areas !== null)
            <option value="">{{ CertificationWords::WHOLE_ORGANIZATION }}</option>
            @include('admin.places.areaOptions', ['rows' => $areas, 'chosen' => $areaChosen])
        @else
            <option value="" selected>{{ $certification?->area?->name ?? CertificationWords::WHOLE_ORGANIZATION }}</option>
        @endif
    </x-field>
    <x-field :form="$form" :faults="$faults" field="validityDays" label="Valid for, in days" width="short" :value="$drawnValidity" hint="Leave empty for one that does not expire. A new figure counts from today for everyone who holds it." autocomplete="off" />
    <x-fits filled="validityDays" :current="$validityTyped" data-testid="certificationRenewal">
        <fieldset class="mb-3" data-testid="renewalMethodsField">
            <legend class="form-label">Renews by</legend>
            @foreach (RenewalMethod::cases() as $method)
                <label class="form-check">
                    <input class="form-check-input" type="checkbox" name="renewalMethods[]" value="{{ $method->value }}" @checked(in_array($method->value, $methodsChosen, true))>
                    <span class="form-check-label">{{ CertificationWords::renewalMethod($method) }}</span>
                    @isset($methodHints[$method->value])
                        <x-fits as="span" :when="'renewalMethods[]:'.$method->value" :current="$methodsChosen" data-testid="renewalMethodHint"><span class="form-hint d-block">{{ $methodHints[$method->value] }}</span></x-fits>
                    @endisset
                </label>
            @endforeach
            <div class="form-hint">With none ticked, it is earned again from the start each time.</div>
            <x-field-error field="renewalMethods" id="certificationMethodsError" />
        </fieldset>
        <x-fits :when="'renewalMethods[]:'.$everyMethod" :current="$methodsChosen" data-testid="certificationRenewalDays">
            <x-field :form="$form" :faults="$faults" field="renewalOpensDays" label="Renewal opens, days before it expires" width="short" :value="$certification === null ? null : (string) $certification->renewalOpensDays" hint="Leave empty for the usual figure." autocomplete="off" />
            <x-field :form="$form" :faults="$faults" field="renewableDaysAfterExpiry" label="Can be renewed, days after it expires" width="short" :value="$certification === null ? null : (string) $certification->renewableDaysAfterExpiry" hint="After that it is earned again from the start. Leave empty for the usual figure." autocomplete="off" />
        </x-fits>
    </x-fits>
    <div class="mb-3" data-testid="certificationGrantedBy">
        <div class="form-label">Granted by</div>
        <p class="form-control-plaintext py-0 mb-0">
            @if ($certification?->program !== null)
                <a href="{{ route('admin.programs.show', ['programId' => $certification->program->id]) }}">{{ $certification->program->name }}</a>
            @else
                None
            @endif
        </p>
        <div class="form-hint">Set on the program's page.</div>
    </div>
    <x-fits filled="validityDays" :current="$validityTyped">
        <x-fits class="mb-3" :when="'renewalMethods[]:'.RenewalMethod::RefresherProgram->value" :current="$methodsChosen" data-testid="certificationRefreshedBy">
            <div class="form-label">Refreshed by</div>
            <p class="form-control-plaintext py-0 mb-0">
                @if ($certification?->refresherProgram !== null)
                    <a href="{{ route('admin.programs.show', ['programId' => $certification->refresherProgram->id]) }}">{{ $certification->refresherProgram->name }}</a>
                @else
                    None
                @endif
            </p>
            <div class="form-hint">Set on the program's page.</div>
        </x-fits>
    </x-fits>
    <input type="hidden" name="removesFromProgramChannel" value="0">
    <x-field :form="$form" :faults="$faults" field="removesFromProgramChannel" id="certificationProgramChannel" label="Remove people from the program's channel when this certification expires or is revoked" type="checkbox" value="1" :checked="$removesFromChannel" hint="Turning this on removes from the program's channel, at the next sync, everyone whose certification has expired or been revoked. Each is told." testid="certificationRemovesFromProgramChannel" />
</div>
