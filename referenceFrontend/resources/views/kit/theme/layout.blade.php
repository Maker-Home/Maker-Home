{{--
    The theme's group Layout (App\Enums\ThemeGroup::Layout), in the layout of the face $face names
    (App\Support\Admin\Face): a navigation bar, navs and tabs in each style, and page headers, each drawn
    with the theme's own markup (<x-kit.element>).
--}}
<x-layouts.face :face="$face" :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.element element="themeNavbars">
        <header class="navbar navbar-expand-md border rounded">
            <div class="container-xl">
                <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#themeNavbarMenu" aria-controls="themeNavbarMenu" aria-expanded="false" aria-label="Open the menu">
                    <span class="navbar-toggler-icon"></span>
                </button>
                <span class="navbar-brand pe-3">Sample</span>
                <div class="collapse navbar-collapse" id="themeNavbarMenu">
                    <ul class="navbar-nav">
                        <li class="nav-item active"><a class="nav-link" href="#themeNavbars"><span class="nav-link-title">Home</span></a></li>
                        <li class="nav-item"><a class="nav-link" href="#themeNavbars"><span class="nav-link-title">Classes</span></a></li>
                        <li class="nav-item"><a class="nav-link" href="#themeNavbars"><span class="nav-link-title">Store</span></a></li>
                    </ul>
                </div>
            </div>
        </header>
    </x-kit.element>

    <x-kit.element element="themeNavsTabs">
        <ul class="nav nav-tabs">
            <li class="nav-item"><a class="nav-link active" aria-current="page" href="#themeNavsTabs">Active</a></li>
            <li class="nav-item"><a class="nav-link" href="#themeNavsTabs">Link</a></li>
            <li class="nav-item"><a class="nav-link disabled" aria-disabled="true">Disabled</a></li>
        </ul>
        <ul class="nav nav-pills">
            <li class="nav-item"><a class="nav-link active" aria-current="page" href="#themeNavsTabs">Active</a></li>
            <li class="nav-item"><a class="nav-link" href="#themeNavsTabs">Link</a></li>
            <li class="nav-item"><a class="nav-link" href="#themeNavsTabs">Link</a></li>
        </ul>
        <ul class="nav nav-underline">
            <li class="nav-item"><a class="nav-link active" aria-current="page" href="#themeNavsTabs">Active</a></li>
            <li class="nav-item"><a class="nav-link" href="#themeNavsTabs">Link</a></li>
        </ul>
        <ul class="nav nav-vertical">
            <li class="nav-item"><a class="nav-link active" aria-current="page" href="#themeNavsTabs">Vertical</a></li>
            <li class="nav-item"><a class="nav-link" href="#themeNavsTabs">Link</a></li>
        </ul>
    </x-kit.element>

    <x-kit.element element="themePageHeaders">
        <div class="page-header">
            <div class="row align-items-center">
                <div class="col">
                    <div class="page-pretitle">Overview</div>
                    <h3 class="page-title">A sample page</h3>
                    <div class="page-subtitle">A line under the title.</div>
                </div>
                <div class="col-auto ms-auto">
                    <div class="btn-list">
                        <a href="#themePageHeaders" class="btn">Edit</a>
                        <a href="#themePageHeaders" class="btn btn-primary">New</a>
                    </div>
                </div>
            </div>
        </div>
        <div class="page-header page-header-border">
            <div class="row align-items-center">
                <div class="col">
                    <h3 class="page-title">With a border under it</h3>
                </div>
            </div>
        </div>
    </x-kit.element>
</x-layouts.face>
