<?php

namespace App\Services\Search;

class WaveIndex
{
    public const FIELD = 'waveOfPids';

    public const IS_WAVE = 'isWave';

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function schemaFields(): array
    {
        return [
            ['name' => self::FIELD, 'type' => 'string[]', 'facet' => true, 'optional' => true],
            ['name' => self::IS_WAVE, 'type' => 'bool', 'facet' => true, 'optional' => true],
        ];
    }
}
