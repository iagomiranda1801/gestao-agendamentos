<?php

namespace App\Filament\App\Support;

use Filament\Navigation\NavigationItem;

class MenuSearch
{
    /** @return list<array{group: ?string, item: NavigationItem, url: string}> */
    public static function results(): array
    {
        $results = [];

        foreach (filament()->getNavigation() as $group) {
            self::addResults($group->getItems(), $group->getLabel(), $results);
        }

        return $results;
    }

    /**
     * @param  iterable<NavigationItem>  $items
     * @param  list<array{group: ?string, item: NavigationItem, url: string}>  $results
     */
    private static function addResults(iterable $items, ?string $group, array &$results): void
    {
        foreach ($items as $item) {
            if (! $item->isVisible()) {
                continue;
            }

            $url = $item->getUrl();

            if (filled($url)) {
                $results[] = ['group' => $group, 'item' => $item, 'url' => $url];
            }

            self::addResults($item->getChildItems(), $group, $results);
        }
    }
}
