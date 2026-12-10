<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The groups of the theme's elements on the component pages (docs/design.md ADM-20, D168), as the theme's
 * own documentation groups them, each a page of its own, /components/theme/{group} and
 * /components/theme/{group}/{face} (App\Http\Controllers\Kit\ShowThemeGroup, resources/views/kit/theme/).
 * Each element is named here by the id of its heading on its group's page, with its name, its one line,
 * the classes that make its variants, and the kit's component that wraps it, where one does, which the
 * overview and the group's page both draw (<x-kit.element>).
 */
enum ThemeGroup: string
{
    case Base = 'base';
    case Layout = 'layout';
    case Components = 'components';
    case Forms = 'forms';

    /**
     * The group that holds an element, and the element's name, line, classes and kit component, by the
     * id of its heading.
     *
     * @param  string  $element  The id of the element's heading on its group's page.
     * @return array{group: self, name: string, line: string, classes: list<string>, kit: ?string}
     *
     * @throws \InvalidArgumentException Where no group holds an element of that id, which is a fault of the view.
     */
    public static function element(string $element): array
    {
        foreach (self::cases() as $group) {
            $elements = $group->elements();
            if (array_key_exists($element, $elements)) {
                return ['group' => $group, ...$elements[$element]];
            }
        }

        throw new \InvalidArgumentException('No group of the theme holds the element '.$element.'.');
    }

    /**
     * The group's title.
     */
    public function title(): string
    {
        return match ($this) {
            self::Base => 'Base',
            self::Layout => 'Layout',
            self::Components => 'Components',
            self::Forms => 'Forms',
        };
    }

    /**
     * The group's name in the row of groups.
     */
    public function label(): string
    {
        return $this->title();
    }

    /**
     * What the group holds, in one sentence: the lead of its page.
     */
    public function line(): string
    {
        return match ($this) {
            self::Base => 'The theme\'s colours, type and long text.',
            self::Layout => 'The theme\'s navigation bar, navs and page headers.',
            self::Components => 'The theme\'s components, each in its variants.',
            self::Forms => 'The theme\'s form controls and their helpers.',
        };
    }

    /**
     * The name of the route of the group's page.
     */
    public function routeName(): string
    {
        return 'kit.theme';
    }

    /**
     * The parameters of the route of the group's page.
     *
     * @param  ?string  $face  `portal` or `admin`; null for the public face.
     * @return array<string, string>
     */
    public function routeParameters(?string $face = null): array
    {
        return $face === null ? ['group' => $this->value] : ['group' => $this->value, 'face' => $face];
    }

    /**
     * The group's elements in the order its page shows them: each by the id of its heading, with its name,
     * its one line, the classes that make its variants and the tag of the kit's component that wraps it,
     * without the `x-`, or null.
     *
     * @return array<string, array{name: string, line: string, classes: list<string>, kit: ?string}>
     */
    public function elements(): array
    {
        return match ($this) {
            self::Base => [
                'themeColors' => ['name' => 'Colors', 'line' => 'The theme\'s colours as text, links, backgrounds and light backgrounds.', 'classes' => ['text-blue', 'link-azure', 'bg-green', 'bg-green-lt', 'text-secondary'], 'kit' => null],
                'themeTypography' => ['name' => 'Typography', 'line' => 'Headings, paragraphs, small and marked text, and rules.', 'classes' => ['h1', 'lead', 'small', 'text-truncate', 'hr'], 'kit' => null],
                'themeProse' => ['name' => 'Prose', 'line' => 'Long text styled as a whole, without a class on each element.', 'classes' => ['prose'], 'kit' => null],
            ],
            self::Layout => [
                'themeNavbars' => ['name' => 'Navbars', 'line' => 'The bar at the top of a page with the brand and the main links.', 'classes' => ['navbar', 'navbar-expand-md', 'navbar-brand', 'navbar-nav', 'nav-link'], 'kit' => null],
                'themeNavsTabs' => ['name' => 'Navs and tabs', 'line' => 'A row of links, as tabs, pills or underlined.', 'classes' => ['nav', 'nav-tabs', 'nav-pills', 'nav-underline', 'nav-vertical'], 'kit' => null],
                'themePageHeaders' => ['name' => 'Page headers', 'line' => 'A page\'s title with a pretitle, a subtitle and its actions.', 'classes' => ['page-header', 'page-pretitle', 'page-title', 'page-subtitle', 'page-header-border'], 'kit' => null],
            ],
            self::Components => [
                'themeAccordion' => ['name' => 'Accordion', 'line' => 'Panels that open one at a time.', 'classes' => ['accordion', 'accordion-item', 'accordion-button', 'accordion-flush', 'accordion-tabs'], 'kit' => null],
                'themeAlert' => ['name' => 'Alert', 'line' => 'A message about the result of an act or a problem to fix.', 'classes' => ['alert', 'alert-success', 'alert-info', 'alert-warning', 'alert-danger', 'alert-important', 'alert-dismissible'], 'kit' => 'alert'],
                'themeAvatar' => ['name' => 'Avatar', 'line' => 'A picture, initials or an icon in a circle or a square.', 'classes' => ['avatar', 'avatar-sm', 'avatar-lg', 'avatar-rounded', 'avatar-list', 'avatar-list-stacked'], 'kit' => 'person-link'],
                'themeBadge' => ['name' => 'Badge', 'line' => 'A small label for a count, a status or a tag.', 'classes' => ['badge', 'bg-blue', 'bg-blue-lt', 'badge-outline', 'badge-pill', 'badge-dot', 'badge-notification'], 'kit' => 'status'],
                'themeBreadcrumb' => ['name' => 'Breadcrumb', 'line' => 'Where a page sits, with links to the levels above it.', 'classes' => ['breadcrumb', 'breadcrumb-item', 'breadcrumb-arrows', 'breadcrumb-dots', 'breadcrumb-muted'], 'kit' => null],
                'themeButton' => ['name' => 'Button', 'line' => 'A button in a colour, a size and a shape.', 'classes' => ['btn', 'btn-primary', 'btn-outline-primary', 'btn-ghost-primary', 'btn-sm', 'btn-lg', 'btn-pill', 'btn-icon', 'btn-loading', 'btn-group'], 'kit' => 'button'],
                'themeCard' => ['name' => 'Card', 'line' => 'A box with a header, a body, a footer and actions.', 'classes' => ['card', 'card-header', 'card-body', 'card-footer', 'card-status-top', 'card-sm', 'card-stacked', 'card-link'], 'kit' => 'card'],
                'themeCardGradient' => ['name' => 'Card gradient', 'line' => 'A card on a coloured gradient.', 'classes' => ['card-gradient', 'card-gradient-primary', 'card-gradient-ocean', 'card-gradient-start', 'card-gradient-animated'], 'kit' => null],
                'themeCarousel' => ['name' => 'Carousel', 'line' => 'Several slides in the space of one, with arrows and indicators.', 'classes' => ['carousel', 'slide', 'carousel-item', 'carousel-indicators', 'carousel-control-prev'], 'kit' => null],
                'themeChat' => ['name' => 'Chat', 'line' => 'A conversation as a column of message bubbles.', 'classes' => ['chat', 'chat-bubbles', 'chat-bubble', 'chat-bubble-me', 'chat-bubble-body'], 'kit' => null],
                'themeConfetti' => ['name' => 'Confetti', 'line' => 'A short shower of coloured pieces over the page.', 'classes' => ['data-bs-toggle="confetti"'], 'kit' => null],
                'themeDatagrid' => ['name' => 'Datagrid', 'line' => 'Labels and values in a grid that reflows.', 'classes' => ['datagrid', 'datagrid-item', 'datagrid-title', 'datagrid-content'], 'kit' => null],
                'themeDivider' => ['name' => 'Divider', 'line' => 'A line between blocks, with a label at the start, the middle or the end.', 'classes' => ['hr-text', 'hr-text-start', 'hr-text-end'], 'kit' => null],
                'themeDropdown' => ['name' => 'Dropdown', 'line' => 'A menu that opens from a button.', 'classes' => ['dropdown', 'dropdown-menu', 'dropdown-item', 'dropdown-header', 'dropdown-divider', 'dropdown-menu-arrow'], 'kit' => 'dropdown'],
                'themeEmpty' => ['name' => 'Empty state', 'line' => 'What stands where there is no content yet.', 'classes' => ['empty', 'empty-icon', 'empty-title', 'empty-subtitle', 'empty-action'], 'kit' => null],
                'themeHoverGallery' => ['name' => 'Hover gallery', 'line' => 'Pictures shown one at a time as the pointer moves across them.', 'classes' => ['hover-gallery', 'hover-gallery-item'], 'kit' => null],
                'themeIcon' => ['name' => 'Icon', 'line' => 'An icon drawn inline, sized and coloured with the text.', 'classes' => ['icon', 'icon-sm', 'icon-md', 'icon-lg', 'icon-inline'], 'kit' => 'icon'],
                'themeIconList' => ['name' => 'Icon list', 'line' => 'A list whose bullets are icons.', 'classes' => ['list-icon', 'list-icon-inline'], 'kit' => null],
                'themeImageLabel' => ['name' => 'Image label', 'line' => 'A short word pinned to a corner of a picture.', 'classes' => ['img-labeled', 'img-label', 'img-label-top-start', 'img-label-bottom-start'], 'kit' => null],
                'themeLegend' => ['name' => 'Legend', 'line' => 'A coloured marker with a name, for a chart or a bar.', 'classes' => ['legend', 'legend-dot', 'legend-blue', 'legend-list', 'legend-value'], 'kit' => null],
                'themeListGroup' => ['name' => 'List group', 'line' => 'A series of related items in one block.', 'classes' => ['list-group', 'list-group-item', 'list-group-flush', 'list-group-item-action', 'list-group-hoverable', 'list-inline-dots'], 'kit' => null],
                'themeMention' => ['name' => 'Mention', 'line' => 'A chip in running text that points at a person, a tag or a colour.', 'classes' => ['mention', 'mention-avatar', 'mention-color', 'mention-count'], 'kit' => null],
                'themeMockupBrowser' => ['name' => 'Mockup browser', 'line' => 'A frame that looks like a browser window, around a preview.', 'classes' => ['mockup-browser', 'mockup-browser-toolbar', 'mockup-browser-url', 'mockup-browser-body', 'mockup-browser-sm'], 'kit' => null],
                'themeModal' => ['name' => 'Modal', 'line' => 'A dialog over the page.', 'classes' => ['modal', 'modal-dialog', 'modal-content', 'modal-header', 'modal-body', 'modal-footer', 'modal-status'], 'kit' => null],
                'themeNavOverflow' => ['name' => 'Nav overflow', 'line' => 'A nav on one line, whose items that do not fit move into More.', 'classes' => ['nav-overflow', 'data-bs-toggle="nav-overflow"'], 'kit' => null],
                'themeOffcanvas' => ['name' => 'Offcanvas', 'line' => 'A panel that slides in from an edge of the screen.', 'classes' => ['offcanvas', 'offcanvas-start', 'offcanvas-end', 'offcanvas-bottom', 'offcanvas-header', 'offcanvas-body'], 'kit' => null],
                'themePagination' => ['name' => 'Pagination', 'line' => 'Links between the pages of a long list.', 'classes' => ['pagination', 'page-item', 'page-link', 'pagination-sm', 'pagination-outline'], 'kit' => 'admin.pager'],
                'themePlaceholder' => ['name' => 'Placeholder', 'line' => 'Grey blocks that hold the place of content still to come.', 'classes' => ['placeholder', 'placeholder-glow', 'placeholder-wave', 'placeholder-xs', 'placeholder-lg'], 'kit' => null],
                'themePopover' => ['name' => 'Popover', 'line' => 'A small box with a title and a body, over its button.', 'classes' => ['data-bs-toggle="popover"', 'data-bs-placement'], 'kit' => null],
                'themePricing' => ['name' => 'Pricing', 'line' => 'A row of plan cards with a price, features and a button.', 'classes' => ['pricing', 'pricing-card', 'pricing-title', 'pricing-price', 'pricing-features', 'featured'], 'kit' => null],
                'themeProgress' => ['name' => 'Progress', 'line' => 'A bar of how much of a task is done.', 'classes' => ['progress', 'progress-bar', 'progress-sm', 'progress-bar-striped', 'progress-bar-indeterminate', 'progress-separated'], 'kit' => null],
                'themeProgressStep' => ['name' => 'Progress steps', 'line' => 'Where a person is in a short flow, as dots.', 'classes' => ['progress-steps', 'progress-steps-item'], 'kit' => null],
                'themeRibbon' => ['name' => 'Ribbon', 'line' => 'A small label pinned to the edge of a card.', 'classes' => ['ribbon', 'ribbon-top', 'ribbon-start', 'ribbon-bookmark'], 'kit' => null],
                'themeSegmentedControl' => ['name' => 'Segmented control', 'line' => 'Options that exclude each other, as one bar.', 'classes' => ['nav-segmented', 'nav-segmented-vertical', 'nav-sm', 'nav-lg'], 'kit' => null],
                'themeShape' => ['name' => 'Shape', 'line' => 'A tinted rounded square that holds one icon.', 'classes' => ['shape', 'shape-sm', 'shape-lg', 'shape-blue', 'shape-green'], 'kit' => null],
                'themeSignal' => ['name' => 'Signal', 'line' => 'Stepped bars that show a level.', 'classes' => ['signal', 'signal-bar', 'active', 'signal-green', 'signal-red'], 'kit' => null],
                'themeSparkline' => ['name' => 'Sparkline', 'line' => 'A tiny chart drawn inline with text.', 'classes' => ['sparkline', 'sparkline-sm', 'sparkline-lg', 'data-bs-toggle="sparkline"'], 'kit' => null],
                'themeSpinner' => ['name' => 'Spinner', 'line' => 'A sign that something is loading.', 'classes' => ['spinner-border', 'spinner-grow', 'spinner-border-sm', 'text-primary'], 'kit' => null],
                'themeStatus' => ['name' => 'Status', 'line' => 'A small coloured label, dot or indicator of a state.', 'classes' => ['status', 'status-green', 'status-dot', 'status-dot-animated', 'status-lite', 'status-indicator'], 'kit' => null],
                'themeStep' => ['name' => 'Steps', 'line' => 'Which steps of a process are done and which is active.', 'classes' => ['steps', 'step-item', 'active', 'steps-green', 'steps-counter'], 'kit' => null],
                'themeSwitchIcon' => ['name' => 'Switch icon', 'line' => 'A button that swaps between two icons when pressed.', 'classes' => ['switch-icon', 'switch-icon-a', 'switch-icon-b', 'switch-icon-fade', 'switch-icon-flip'], 'kit' => null],
                'themeTab' => ['name' => 'Tabs', 'line' => 'Views of one place switched by tabs.', 'classes' => ['card-tabs', 'nav-tabs', 'tab-content', 'tab-pane', 'data-bs-toggle="tab"'], 'kit' => null],
                'themeTable' => ['name' => 'Table', 'line' => 'Rows of data, in a card or on its own.', 'classes' => ['table', 'table-vcenter', 'table-striped', 'table-hover', 'table-responsive', 'card-table'], 'kit' => 'table'],
                'themeTag' => ['name' => 'Tag', 'line' => 'Compact values, each with an optional remove mark.', 'classes' => ['tag', 'tag-list', 'tag-badge', 'tag-avatar', 'tag-check'], 'kit' => null],
                'themeTextShimmer' => ['name' => 'Text shimmer', 'line' => 'A highlight that sweeps across a short label while a task runs.', 'classes' => ['text-shimmer'], 'kit' => null],
                'themeTimeline' => ['name' => 'Timeline', 'line' => 'Events in order, each with an icon and a card.', 'classes' => ['timeline', 'timeline-event', 'timeline-event-icon', 'timeline-event-card', 'timeline-simple'], 'kit' => null],
                'themeToast' => ['name' => 'Toast', 'line' => 'A small message shown for a few seconds.', 'classes' => ['toast', 'toast-header', 'toast-body', 'show'], 'kit' => null],
                'themeTooltip' => ['name' => 'Tooltip', 'line' => 'A short label shown while a control is pointed at or focused.', 'classes' => ['data-bs-toggle="tooltip"', 'data-bs-placement'], 'kit' => null],
                'themeTracking' => ['name' => 'Tracking', 'line' => 'A row of coloured blocks, one state for each period.', 'classes' => ['tracking', 'tracking-block', 'tracking-squares'], 'kit' => null],
                'themeTrending' => ['name' => 'Trending', 'line' => 'A number with an arrow and a colour for its direction.', 'classes' => ['text-green', 'text-red', 'icon-sm'], 'kit' => null],
            ],
            self::Forms => [
                'themeColorCheck' => ['name' => 'Color check', 'line' => 'Checkboxes and radios drawn as colour swatches.', 'classes' => ['form-colorinput', 'form-colorinput-input', 'form-colorinput-color', 'form-colorinput-light'], 'kit' => null],
                'themeFormElements' => ['name' => 'Form elements', 'line' => 'Inputs, selects, textareas, checks, radios, switches and input groups.', 'classes' => ['form-control', 'form-select', 'form-check', 'form-switch', 'input-group', 'form-control-sm', 'form-control-rounded'], 'kit' => 'field'],
                'themeFieldset' => ['name' => 'Fieldset', 'line' => 'Fields grouped under a legend.', 'classes' => ['form-fieldset'], 'kit' => null],
                'themeFloatingLabels' => ['name' => 'Floating labels', 'line' => 'A label inside its field that moves up once something is typed.', 'classes' => ['form-floating'], 'kit' => null],
                'themeFormHelpers' => ['name' => 'Form helpers', 'line' => 'A help mark, a required mark, a hint and a description beside a label.', 'classes' => ['form-help', 'required', 'form-hint', 'form-label-description'], 'kit' => null],
                'themeImageCheck' => ['name' => 'Image check', 'line' => 'Checkboxes and radios with a picture as their label.', 'classes' => ['form-imagecheck', 'form-imagecheck-input', 'form-imagecheck-figure', 'form-imagecheck-image'], 'kit' => null],
                'themeNumberInput' => ['name' => 'Number input', 'line' => 'A number with Decrease and Increase beside it.', 'classes' => ['number-input', 'data-bs-toggle="number-input"'], 'kit' => null],
                'themeOtpInput' => ['name' => 'OTP input', 'line' => 'One field drawn as a box for each character of a code.', 'classes' => ['otp', 'otp-connected', 'otp-sm', 'otp-lg', 'data-bs-toggle="otp"'], 'kit' => null],
                'themeSelectGroup' => ['name' => 'Select group', 'line' => 'Radios or checkboxes drawn as buttons, pills or boxes.', 'classes' => ['form-selectgroup', 'form-selectgroup-item', 'form-selectgroup-pills', 'form-selectgroup-boxes'], 'kit' => null],
                'themeStrength' => ['name' => 'Strength', 'line' => 'A bar that rates a password as it is typed.', 'classes' => ['strength', 'strength-segment', 'strength-text', 'data-bs-strength'], 'kit' => null],
                'themeValidation' => ['name' => 'Validation', 'line' => 'A field marked valid or invalid, with its message under it.', 'classes' => ['is-valid', 'is-invalid', 'valid-feedback', 'invalid-feedback', 'is-valid-lite'], 'kit' => null],
            ],
        };
    }
}
