{{--
    The theme's group Forms (App\Enums\ThemeGroup::Forms), in the layout of the face $face names
    (App\Support\Admin\Face): colour and picture checks, the form elements, a fieldset, floating labels,
    the helpers, a number, a code of characters, select groups, a password's strength and validation, each
    drawn with the theme's own markup (<x-kit.element>). No form here sends anything.
--}}
@php
    $picture = static fn (string $color): string => 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="120" height="90"><rect width="120" height="90" fill="'.$color.'"/></svg>');
@endphp
<x-layouts.face :face="$face" :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.element element="themeColorCheck">
        <div class="row g-2" role="radiogroup" aria-label="Sample colour">
            @foreach (['blue', 'green', 'yellow', 'red', 'white'] as $color)
                <div class="col-auto">
                    <label class="form-colorinput {{ $color === 'white' ? 'form-colorinput-light' : '' }}">
                        <input name="themeColor" type="radio" value="{{ $color }}" class="form-colorinput-input" aria-label="{{ ucfirst($color) }}" @checked($color === 'blue')>
                        <span class="form-colorinput-color bg-{{ $color }}"></span>
                    </label>
                </div>
            @endforeach
        </div>
    </x-kit.element>

    <x-kit.element element="themeFormElements">
        <div class="mb-3">
            <label class="form-label" for="themeInput">Text</label>
            <input type="text" class="form-control" id="themeInput" placeholder="Sample words">
        </div>
        <div class="mb-3">
            <label class="form-label" for="themeInputSmall">Small and rounded</label>
            <input type="text" class="form-control form-control-sm form-control-rounded" id="themeInputSmall">
        </div>
        <div class="mb-3">
            <label class="form-label" for="themeSelect">Select</label>
            <select class="form-select" id="themeSelect"><option>First choice</option><option>Second choice</option></select>
        </div>
        <div class="mb-3">
            <label class="form-label" for="themeTextarea">Textarea</label>
            <textarea class="form-control" id="themeTextarea" rows="2"></textarea>
        </div>
        <div class="mb-3">
            <label class="form-label" for="themeInputGroup">Input group</label>
            <div class="input-group">
                <span class="input-group-text">$</span>
                <input type="text" class="form-control" id="themeInputGroup">
                <span class="input-group-text">.00</span>
            </div>
        </div>
        <div class="mb-3">
            <label class="form-check"><input class="form-check-input" type="checkbox" checked><span class="form-check-label">Checkbox</span></label>
            <label class="form-check"><input class="form-check-input" type="radio" name="themeRadio" checked><span class="form-check-label">Radio</span></label>
            <label class="form-check form-switch"><input class="form-check-input" type="checkbox"><span class="form-check-label">Switch</span></label>
        </div>
    </x-kit.element>

    <x-kit.element element="themeFieldset">
        <fieldset class="form-fieldset">
            <legend class="form-label">Contact details</legend>
            <div class="mb-3">
                <label class="form-label required" for="themeFieldsetName">Name</label>
                <input type="text" id="themeFieldsetName" class="form-control">
            </div>
            <div>
                <label class="form-label" for="themeFieldsetPhone">Phone</label>
                <input type="tel" id="themeFieldsetPhone" class="form-control">
            </div>
        </fieldset>
    </x-kit.element>

    <x-kit.element element="themeFloatingLabels">
        <div class="form-floating mb-3">
            <input type="email" class="form-control" id="themeFloatingEmail" placeholder="someone@example.org">
            <label for="themeFloatingEmail">Email address</label>
        </div>
        <div class="form-floating">
            <select class="form-select" id="themeFloatingSelect"><option>First choice</option><option>Second choice</option></select>
            <label for="themeFloatingSelect">Choice</label>
        </div>
    </x-kit.element>

    <x-kit.element element="themeFormHelpers">
        <label class="form-label required" for="themeHelped">Name <span class="form-label-description">0/40</span></label>
        <input type="text" class="form-control" id="themeHelped" aria-describedby="themeHelpedHint">
        <small class="form-hint" id="themeHelpedHint">As it should appear on the badge.</small>
        <p class="mt-2 mb-0">A help mark: <span class="form-help" tabindex="0" role="button" aria-label="Help" data-bs-toggle="popover" data-bs-placement="top" data-bs-content="A sample sentence of help.">?</span></p>
    </x-kit.element>

    <x-kit.element element="themeImageCheck">
        <div class="row g-2">
            @foreach (['#5b7fa6' => 'Blue picture', '#6aa84f' => 'Green picture', '#c27c0e' => 'Amber picture'] as $color => $alt)
                <div class="col-4 col-sm-2">
                    <label class="form-imagecheck mb-2">
                        <input name="themeImageCheck" type="checkbox" class="form-imagecheck-input" @checked($loop->first)>
                        <span class="form-imagecheck-figure"><img src="{{ $picture($color) }}" alt="{{ $alt }}" class="form-imagecheck-image"></span>
                    </label>
                </div>
            @endforeach
        </div>
    </x-kit.element>

    <x-kit.element element="themeNumberInput">
        <label class="form-label" for="themeNumber">Quantity</label>
        <input type="text" class="form-control" id="themeNumber" value="1" min="1" max="99" data-bs-toggle="number-input">
    </x-kit.element>

    <x-kit.element element="themeOtpInput">
        <div class="otp mb-3" data-bs-toggle="otp" data-bs-length="6">
            <input type="text" aria-label="Sample code">
        </div>
        <div class="otp otp-connected otp-sm" data-bs-toggle="otp" data-bs-length="4">
            <input type="text" aria-label="Sample short code">
        </div>
    </x-kit.element>

    <x-kit.element element="themeSelectGroup">
        <div class="form-selectgroup mb-3">
            @foreach (['Small', 'Medium', 'Large'] as $size)
                <label class="form-selectgroup-item">
                    <input type="radio" name="themeSize" value="{{ $size }}" class="form-selectgroup-input" @checked($loop->first)>
                    <span class="form-selectgroup-label">{{ $size }}</span>
                </label>
            @endforeach
        </div>
        <div class="form-selectgroup form-selectgroup-pills mb-3">
            @foreach (['Wood', 'Metal', 'Textiles'] as $tag)
                <label class="form-selectgroup-item">
                    <input type="checkbox" name="themeTags" value="{{ $tag }}" class="form-selectgroup-input" @checked($loop->first)>
                    <span class="form-selectgroup-label">{{ $tag }}</span>
                </label>
            @endforeach
        </div>
        <div class="form-selectgroup form-selectgroup-boxes d-flex flex-column">
            @foreach (['Monthly', 'Yearly'] as $term)
                <label class="form-selectgroup-item flex-fill">
                    <input type="radio" name="themeTerm" value="{{ $term }}" class="form-selectgroup-input" @checked($loop->first)>
                    <span class="form-selectgroup-label d-flex align-items-center p-3">
                        <span class="me-3"><span class="form-selectgroup-check"></span></span>
                        <span>{{ $term }}</span>
                    </span>
                </label>
            @endforeach
        </div>
    </x-kit.element>

    <x-kit.element element="themeStrength">
        <label class="form-label" for="themeStrengthPassword">Password</label>
        <input type="password" id="themeStrengthPassword" class="form-control" autocomplete="new-password">
        <div class="strength" data-bs-strength="true" aria-label="Password strength">
            <span class="strength-segment"></span>
            <span class="strength-segment"></span>
            <span class="strength-segment"></span>
            <span class="strength-segment"></span>
        </div>
        <div class="strength-text"></div>
    </x-kit.element>

    <x-kit.element element="themeValidation">
        <div class="mb-3">
            <label class="form-label" for="themeValid">Valid</label>
            <input type="text" id="themeValid" class="form-control is-valid" value="Sample" aria-describedby="themeValidLine">
            <div class="valid-feedback" id="themeValidLine">Looks right.</div>
        </div>
        <div class="mb-3">
            <label class="form-label" for="themeInvalid">Invalid</label>
            <input type="text" id="themeInvalid" class="form-control is-invalid" aria-invalid="true" aria-describedby="themeInvalidLine">
            <div class="invalid-feedback" id="themeInvalidLine">This field is needed.</div>
        </div>
        <div>
            <label class="form-label" for="themeValidLite">Valid, lite</label>
            <input type="text" id="themeValidLite" class="form-control is-valid-lite" value="Sample">
        </div>
    </x-kit.element>
</x-layouts.face>
