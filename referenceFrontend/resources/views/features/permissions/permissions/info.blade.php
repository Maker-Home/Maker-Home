{{--
    The information mark of a permission, a tick or a column of the permissions (<x-feature::permissions.permissions>) that has a
    sentence: a small round "i" after its label, and the sentence in the component's hint, which shows while
    the pointer is on the mark or the keyboard's focus is, and when it is tapped (public/assets/permissions.js
    opens it on a press and closes it on Escape or a press elsewhere). The sentence is the mark's accessible
    description, never page text. `id` names the hint, `about` is what the mark is about, for its name, and
    `sentence` the sentence.
--}}
@props(['id', 'about', 'sentence'])
<span class="mh-perms__info" data-mh-perms-info>
    <button type="button" class="form-help mh-perms__info-mark" aria-label="About {{ $about }}" aria-describedby="{{ $id }}" aria-expanded="false" data-mh-perms-info-mark data-testid="{{ $id }}Mark">i</button>
    <span class="mh-perms__hint" role="tooltip" id="{{ $id }}" data-testid="{{ $id }}">{{ $sentence }}</span>
</span>
