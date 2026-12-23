<?php

namespace App\Http\Resources\Api\V2;

use App\Services\Waves\Wave;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Wave $resource
 */
class WaveResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->resource->id,
            'pid' => $this->resource->pid,
            'title' => $this->resource->title,
            'wave' => [
                'id' => $this->resource->waveId,
                'type' => $this->resource->type,
                'number' => $this->resource->number,
                'label' => $this->resource->label,
            ],
            'start_date' => $this->resource->startDate,
            'end_date' => $this->resource->endDate,
        ];
    }
}
