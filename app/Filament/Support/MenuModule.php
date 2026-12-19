<?php

namespace App\Filament\Support;

use Filament\Navigation\NavigationGroup;

/**
 * The rows of a panel's menu, in the style of HumIQ's: an icon on a tile in the row's own hue (resources/svg/menu), and
 * on a module a small plus that turns into a minus as it opens. A caption stands above the first row of each section.
 * theme.css lists the captions and the hues.
 */
class MenuModule
{
    /**
     * A module: one row with its pages under it, one module open at a time (components.sidebar-one-open-module). Its
     * tile stands for it when the menu is collapsed: hovering names it, clicking lists its pages. Worth it from two
     * pages up; a single page belongs in pages(), one click away.
     */
    public static function make(string $label, string $icon, string $hue, string $section): NavigationGroup
    {
        return NavigationGroup::make($label)
            ->icon($icon)
            ->collapsible()
            ->extraSidebarAttributes(['class' => 're-module', 'data-section' => $section, 'data-hue' => $hue]);
    }

    /**
     * Pages that stand alone in $section: each is a row of its own, looks like a module and is always in view.
     */
    public static function pages(string $section, string $hue): NavigationGroup
    {
        return NavigationGroup::make($section)
            ->collapsible(false)
            ->extraSidebarAttributes(['class' => 're-module', 'data-section' => $section, 'data-hue' => $hue]);
    }
}
