<?php

namespace App\Services\Beauty;

use App\Models\Service;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class BeautyServiceMenu
{
    public const LABELS = [
        'lashes' => 'Alongamento de cílios',
        'laser' => 'Depilação a laser',
        'skin' => 'Limpeza de pele',
        'brows' => 'Sobrancelhas',
        'gloss' => 'Hidra Gloss',
    ];

    private const ALIASES = [
        'lashes' => ['alongamento de cilios', 'extensao de cilios', 'volume 5d', 'volume brasileiro', 'volume russo', 'cilios'],
        'laser' => ['depilacao a laser', 'laser'],
        'skin' => ['limpeza de pele'],
        'brows' => ['sobrancelha', 'sobrancelhas'],
        'gloss' => ['hidra gloss', 'hydra gloss', 'hidragloss', 'hydragloss'],
    ];

    public static function defaults(): array
    {
        $options = [];
        foreach (self::LABELS as $category => $label) {
            $options[] = ['label' => $label, 'category' => $category, 'service_ids' => []];
        }

        return $options;
    }

    public static function options(array $definition): array
    {
        return array_values($definition['services'] ?? self::defaults());
    }

    public static function labels(array $definition): array
    {
        return array_column(self::options($definition), 'label');
    }

    public static function matches(array $option, string $text): bool
    {
        $aliases = self::ALIASES[$option['category'] ?? ''] ?? [];
        if (($option['category'] ?? null) === 'laser') {
            $aliases[] = 'depilacao';
        }

        return self::containsAny($text, [$option['label'], ...$aliases]);
    }

    /** @param Collection<int, Service> $services */
    public static function services(array $option, Collection $services): Collection
    {
        $linked = array_map('intval', $option['service_ids'] ?? []);
        if ($linked !== []) {
            return $services->whereIn('id', $linked)->values();
        }
        $aliases = self::ALIASES[$option['category'] ?? ''] ?? [];

        return $services->filter(fn (Service $service): bool => self::containsAny($service->name, [$option['label'], ...$aliases]))->values();
    }

    public static function selection(array $options, string $text): ?array
    {
        $normalized = self::normalize($text);
        if (preg_match('/^(?:opcao )?([1-9])$/', $normalized, $match)) {
            return $options[(int) $match[1] - 1] ?? null;
        }
        foreach ($options as $option) {
            if (self::normalize($option['label']) === $normalized) {
                return $option;
            }
        }

        if (strlen($normalized) < 3) {
            return null;
        }
        $variants = array_values(array_filter($options, fn (array $option): bool => isset($option['service_id'])
            && str_contains(' '.self::normalize($option['label']).' ', ' '.$normalized.' ')));

        return count($variants) === 1 ? $variants[0] : null;
    }

    public static function normalize(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($text))));
    }

    private static function containsAny(string $text, array $labels): bool
    {
        $haystack = ' '.self::normalize($text).' ';
        foreach ($labels as $label) {
            $needle = self::normalize($label);
            if ($needle !== '' && str_contains($haystack, ' '.$needle.' ')) {
                return true;
            }
        }

        return false;
    }
}
