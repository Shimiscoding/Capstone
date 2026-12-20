<?php

namespace App\Events;

use App\Models\OfficerLocation;
use App\Services\OfficerLocationService;
use App\Support\OfficerLocationData;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class OfficerLocationUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public OfficerLocation $location) {}

    public function broadcastOn(): array
    {
        $teamId = $this->location->officer->supervisor_id;

        return $teamId ? [new PrivateChannel('team.'.$teamId.'.locations')] : [];
    }

    public function broadcastAs(): string
    {
        return 'OfficerLocationUpdated';
    }

    public function broadcastWith(): array
    {
        return ['officer' => OfficerLocationData::make($this->location->officer, $this->location, app(OfficerLocationService::class))];
    }
}
