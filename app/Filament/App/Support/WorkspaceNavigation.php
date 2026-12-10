<?php

namespace App\Filament\App\Support;

use App\Support\Segment;
use Filament\Navigation\NavigationItem;

class WorkspaceNavigation
{
    public static function usesCompactMenu(?string $panelId): bool
    {
        return in_array($panelId, [
            Segment::DEFAULT_PANEL,
            Segment::panelId('salon'),
            Segment::panelId('tattoo'),
        ], true);
    }

    /** @return list<array{group: ?string, item: NavigationItem, url: string}> */
    public static function searchResults(): array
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
