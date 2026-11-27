<?php

declare(strict_types=1);

namespace App\Support\Kit;

use Illuminate\View\ComponentAttributeBag;

/**
 * The attributes a page gives a component of the kit's dropdown button (<x-dropdown> and its parts),
 * written onto the element it draws: a bare one bare, as `data-mh-pill` is given, where Laravel's own
 * writing of the bag would repeat its name as its value. An attribute given false or null is left out.
 */
final readonly class WrittenAttributes
{
    /**
     * The attributes as markup, each led by a space.
     *
     * @param  ComponentAttributeBag  $attributes  What the page gave the component.
     * @param  list<string>  $except  The attributes the component writes itself, as its class.
     * @return string The markup, empty where nothing is left.
     */
    public static function of(ComponentAttributeBag $attributes, array $except = ['class']): string
    {
        $written = '';
        foreach ($attributes->except($except)->getAttributes() as $key => $given) {
            if ($given !== false && $given !== null) {
                $written .= ' '.$key.($given === true ? '' : '="'.e(trim(is_scalar($given) ? (string) $given : '')).'"');
            }
        }

        return $written;
    }
}
