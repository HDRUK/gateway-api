<?php

namespace App\Partners\Abpi;

use InvalidArgumentException;

/**
 * Sorts an ABPI free-text answer into the filter categories in
 * config/abpi_facets.php. A record may fall in several categories, listed in
 * the config's order; text that matches none is "Other".
 */
class AbpiFacetClassifier
{
    public const OTHER = 'Other';

    /** @return string[]|null null when there is no text to sort */
    public function classify(string $facet, ?string $text): ?array
    {
        $config = config("abpi_facets.{$facet}");
        if (!is_array($config)) {
            throw new InvalidArgumentException("Unknown ABPI facet \"{$facet}\"");
        }

        $text = trim((string) $text);
        if ($text === '') {
            return null;
        }

        $matched = [];
        foreach ($config['categories'] as $category => $patterns) {
            foreach ($patterns as $pattern) {
                if (preg_match('/' . str_replace('/', '\/', $pattern) . '/iu', $text)) {
                    $matched[] = $category;
                    break;
                }
            }
        }

        return $matched ?: [self::OTHER];
    }

    public const UK_WIDE = 'UK-wide';

    /** The facets shown with a dataset, in the order the page shows them. */
    public const RECORD_FACETS = ['therapeuticArea', 'sampleType', 'dataHeld', 'nation'];

    /**
     * Every facet's categories for one record's abpi block, or null when the
     * record has no abpi answers at all.
     *
     * @return array<string, string[]|null>|null
     */
    public function categoriesFor(array $abpi): ?array
    {
        if (!$abpi) {
            return null;
        }

        $categories = [];
        foreach (self::RECORD_FACETS as $facet) {
            $text = data_get($abpi, $this->path($facet));
            $categories[$facet] = $this->classify($facet, is_string($text) ? $text : null);
        }

        // "Manchester, England, UK" is in England; UK-wide only when it is all
        // the location says.
        $nations = $categories['nation'] ?? null;
        if ($nations && count($nations) > 1 && in_array(self::UK_WIDE, $nations, true)) {
            $categories['nation'] = array_values(array_diff($nations, [self::UK_WIDE]));
        }

        return $categories;
    }

    /** The facet's source field, relative to the abpi block. */
    public function path(string $facet): string
    {
        return config("abpi_facets.{$facet}.path");
    }
}
