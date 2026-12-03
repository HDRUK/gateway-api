<?php

namespace App\Partners;

/**
 * The partner extensions registered in config/partners.php, by partner
 * context. Read from config on each call, so a test can register its own.
 */
class PartnerExtensions
{
    /** @var array<class-string, PartnerExtension> */
    private array $instances = [];

    public function for(?string $partnerContext): ?PartnerExtension
    {
        $class = $partnerContext !== null
            ? config("partners.extensions.{$partnerContext}")
            : null;

        return $class ? $this->instance($class) : null;
    }

    /**
     * @return PartnerExtension[]
     */
    public function all(): array
    {
        return array_values(array_map(
            fn (string $class) => $this->instance($class),
            config('partners.extensions', []),
        ));
    }

    /**
     * Every extension's Typesense field definitions.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchFields(): array
    {
        return array_merge([], ...array_map(fn (PartnerExtension $e) => $e->searchFields(), $this->all()));
    }

    /**
     * Names of the extension fields that are faceted, and so filterable.
     *
     * @return string[]
     */
    public function facetFields(): array
    {
        return array_values(array_column(
            array_filter($this->searchFields(), fn (array $field) => $field['facet'] ?? false),
            'name',
        ));
    }

    /**
     * @param  class-string  $class
     */
    private function instance(string $class): PartnerExtension
    {
        return $this->instances[$class] ??= app($class);
    }
}
