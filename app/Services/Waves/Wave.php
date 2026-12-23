<?php

namespace App\Services\Waves;

readonly class Wave
{
    public function __construct(
        public int $id,
        public string $pid,
        public string $title,
        public ?string $waveId,
        public ?string $type,
        public ?int $number,
        public ?string $label,
        public ?string $startDate,
        public ?string $endDate,
    ) {
    }
}
