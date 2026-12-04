<?php

namespace App\Contracts;

use App\Models\DatasetVersion;

/**
 * A Typesense collection of documents that Typesense embeds on
 * import. Implemented through the IndexesEmbeddedDocuments trait.
 */
interface EmbeddedDocumentIndex
{
    public static function enabled(): bool;

    public static function collectionName(): string;

    public static function configKey(): string;

    public static function setting(string $key, mixed $default = null): mixed;

    /** @return string[] */
    public static function partners(): array;

    public static function indexesPartner(string $partner): bool;

    public static function documentNoun(): string;

    public function schema(): array;

    public function documentsFor(DatasetVersion $version): array;

    /** @param  callable(string $event, array $context): void|null  $progress */
    public function rebuild(?callable $progress = null, bool $resume = false): int;

    public function syncDataset(int $datasetId): int;

    public function removeDataset(int $datasetId): void;
}
