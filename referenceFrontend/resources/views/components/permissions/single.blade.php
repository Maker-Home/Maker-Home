{{--
    One single permission of the permissions (<x-permissions>), under its column or its tick in an opened
    row, or in the list "Also". On a form it is its own tick box, sent under the component's name with its
    key as the value and labelled by that key's words, both from the one permission object; where the maker
    lacks it or the reach can't carry it, it is drawn disabled with its words, and where it is given all
    the same a hidden field sends it as it was. Read only it is a mark. After its words the information mark
    of its sentence, where it has one (<x-permissions.info>). Then its key in a fixed-width font,
    "Personal data" and what a holding of it can be limited to, and at the right what the screen draws
    there. Its longer description, the catalogue's meaning, is not drawn: it stays in the API. The text a search reads is its words
    and its key. `shown` is what the component draws, `permission` the permission, `box` the id of the cell
    or tick it is under, or null.
--}}
@props(['shown', 'permission', 'box' => null])
@use('App\Support\Admin\Permissions\Given')
@use('App\Support\Admin\Permissions\PermissionsMode')
@use('App\Support\Admin\Permissions\PermissionsShown')
@php
    $singleId = $shown->singleId($permission);
    $withheld = $shown->withheld($permission);
    $ticked = $shown->ticked($permission);
    $limits = PermissionsShown::limitWords($permission);
    $aside = $shown->aside($permission);
    $unusable = $shown->unusableItself($permission);
@endphp
<li @class(['mh-perms__single', 'mh-perms__single--withheld' => $withheld !== null]) data-mh-perms-single-of="{{ $permission->key }}" data-mh-perms-search="{{ $permission->words }} {{ $permission->key }}" data-mh-perms-state="{{ $ticked ? 'all' : 'none' }}" data-testid="{{ $singleId }}">
    @if ($shown->mode->sets())
        <input type="checkbox" class="form-check-input" id="{{ $singleId }}" name="{{ $shown->name }}[]" value="{{ $permission->key }}" data-mh-perms-single @if ($box !== null) data-mh-perms-in="{{ $box }}" @endif @if ($shown->givenItself($permission)) data-mh-perms-given @endif @if ($withheld !== null) data-mh-perms-withheld aria-describedby="{{ $singleId }}-words" @endif @checked($ticked) @disabled($withheld !== null || $shown->underAll($permission))>
        @if ($shown->carried($permission))
            <input type="hidden" name="{{ $shown->name }}[]" value="{{ $permission->key }}" data-mh-perms-carried>
        @endif
    @else
        <span class="mh-perms__mark mh-perms__mark--{{ $shown->mode === PermissionsMode::Catalogue ? 'neutral' : ($unusable ? 'unusable' : ($ticked ? 'all' : 'none')) }}" role="img" aria-label="{{ $shown->markWords($ticked ? Given::All : Given::None, $unusable) }}"></span>
    @endif
    <span class="mh-perms__words-line">
        @if ($shown->mode->sets())
            <label class="mh-perms__words-of" for="{{ $singleId }}">{{ $permission->words }}</label>
        @else
            <span class="mh-perms__words-of">{{ $permission->words }}</span>
        @endif
        @if ($permission->sentence !== null)
            <x-permissions.info :id="$singleId.'-about'" :about="$permission->words" :sentence="$permission->sentence" />
        @endif
    </span>
    <span class="mh-perms__about">
        <code class="mh-perms__key">{{ $permission->key }}</code>
        @if ($permission->readsPersonalData)
            <span class="badge mh-perms__badge">{{ PermissionsShown::PERSONAL_DATA }}</span>
        @endif
        @if ($limits !== null)
            <span class="badge mh-perms__badge">{{ $limits }}</span>
        @endif
        @if ($withheld !== null)
            <small class="mh-perms__withheld" id="{{ $singleId }}-words">{{ $withheld }}</small>
        @endif
    </span>
    @if ($aside !== null)
        <span class="mh-perms__aside" data-testid="{{ $singleId }}Aside">{{ $aside }}</span>
    @endif
</li>
