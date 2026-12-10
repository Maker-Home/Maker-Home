{{--
    The kit's group Start here (App\Enums\KitGroup::Start), in the layout of the face $face names
    (App\Support\Admin\Face): the three layouts, the three shells, the approved sketches with the parts
    they need (kit/sketchParts.blade.php), and the page head, which this page's own head shows. Each part
    is an <x-kit.part>: its guide, its samples and where it stands.
--}}
<x-layouts.face :face="$face" :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.part part="layoutsTitle" testid="layouts" :tag="['x-layouts.public', 'x-layouts.portal', 'x-layouts.admin']" :pages="['Every page']">
        <x-slot:not>A look of a page's own. A page shared by every face, as the dialog that confirms it is you, is drawn in the face of the page it serves (<code>&lt;x-layouts.face&gt;</code>).</x-slot:not>
        <x-slot:how>Each layout passes to the one page shell, which draws the header, the area's menu, the footer and the notices. A page gives its layout its title and its width, full or reading, never a measurement.</x-slot:how>
        <p class="mh-kit-part__line">This page is drawn in the {{ $face->value }} layout. The links in its head draw it in each of the others.</p>
    </x-kit.part>

    <x-kit.part part="shellsTitle" testid="shells" tag="x-layouts.page" :pages="['Every page']">
        <x-slot:not>Building a page: a page takes its area's <x-kit.link part="layoutsTitle">layout</x-kit.link>, never the shell itself.</x-slot:not>
        <x-slot:how>The shell draws the header with the brand, the area's menu, the switch and the account menu, the footer with the link to the source, and the one empty dialog the modal fills. Here its entries are sample words, so it is seen without a sign-in.</x-slot:how>
        <nav aria-label="The shells" data-testid="shellPages">
            <ul class="nav nav-pills">
                @foreach (['public' => 'Public shell', 'member' => 'Member shell', 'admin' => 'Admin shell'] as $area => $label)
                    <li class="nav-item"><a class="nav-link" href="{{ route('kit.shell', ['area' => $area]) }}">{{ $label }}</a></li>
                @endforeach
            </ul>
        </nav>
    </x-kit.part>

    <x-kit.part part="sketchPartsTitle" testid="sketchParts" :tag="['x-hero', 'x-event-panel', 'x-card plain']" :pages="['Home', 'Classes']">
        <x-slot:not>The admin screens, which are built from the parts of the other groups. A page whose look departs from the sketches is shown to the project lead first.</x-slot:not>
        <x-slot:how>Each sketch is drawn whole from the kit's parts on a page of its own, so a page can be held to it. The headline block is the page's one h1; here it is drawn under this page's title.</x-slot:how>
        @include('kit.sketchParts')
    </x-kit.part>

    <x-kit.part part="pageHeadTitle" testid="pageHead" tag="x-page-header" :pages="['Sign in', 'Events', 'My registrations', 'Security', 'Documents']" more>
        <x-slot:not>A record's page in sections, whose head is <x-kit.link part="recordLinkTitle">the record's head</x-kit.link>. Never an h1 written by hand.</x-slot:not>
        <x-slot:how>It draws the way back, the title as the page's one h1, the line under it, and on the right the page's actions, the main one last, the rest in More. A page whose own content leads draws its title heard and not seen.</x-slot:how>
        <p class="mh-kit-part__line">This page's own head is one: its title, its line, Frontend components as the way back, and the links to the other layouts as its actions.</p>
    </x-kit.part>
</x-layouts.face>
