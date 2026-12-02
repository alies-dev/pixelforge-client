<?php

namespace App\Events;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A generation was created ($from = null) or moved forward; dispatched after commit.
 * Broadcast-ready: implementing ShouldBroadcast is all Reverb + Inertia live props need.
 */
final class GenerationStatusChanged
{
    use Dispatchable;

    public function __construct(
        public Generation $generation,
        public ?GenerationStatus $from,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("App.Models.User.{$this->generation->user_id}");
    }

    public function broadcastAs(): string
    {
        return 'generation.updated';
    }
}
