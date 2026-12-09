<?php

namespace App\Services;

use Carbon\Carbon;
use App\Models\Federation;
use Illuminate\Database\Eloquent\Collection;

class GatewayMetadataIngestionService
{
    private int $teamId = -1;
    private string $timezone = 'Europe/London';
    private int $federationId;

    public function setTeam(int $teamId): void
    {
        $this->teamId = $teamId;
    }

    public function getTeam(): int
    {
        return $this->teamId;
    }

    public function setFederation(int $federationId)
    {
        $this->federationId = $federationId;
        return $this;
    }

    public function getActiveFederations(): Collection
    {
        return Federation::with('team')->where([
            'enabled' => 1,
            'tested' => 1,
            'run_time_hour' => Carbon::now($this->timezone)->hour,
            'run_time_minute' => Carbon::now($this->timezone)->minute,
            'is_running' => 0,
        ])->get();
    }

    public function getActiveFederationsById(): ?Federation
    {
        return Federation::with('team')->where([
            'enabled' => 1,
            'tested' => 1,
            'id' => $this->federationId,
            'is_running' => 0,
        ])->first();
    }
}
