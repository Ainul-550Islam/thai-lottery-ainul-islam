<?php

declare(strict_types=1);

namespace App\Events;

use App\Events\Concerns\BroadcastsOnNotificationsLane;
use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * "A published result changed" - a nudge to every open Draws & Results page.
 *
 * IT CARRIES NO RESULT
 * The payload is a timestamp and nothing else. The page answers it by re-reading its
 * own state endpoint, which is authenticated and applies every visibility rule, so
 * this public-channel event can never leak a number and a forged or replayed copy can
 * do no more than cause one extra refresh.
 *
 * WHY IT EXISTS NEXT TO draw.result.published
 * DrawResultPublished covers the draws the confirmation boundary publishes (GLO and
 * the digit games). The PCSO lane publishes through its own import service and raises
 * no event at all. DrawsResultsCacheInvalidator raises this one for every lane, so
 * the page needs a single subscription to hear about all four lotteries.
 *
 * Same channel and queue lane as the other draw broadcasts (`draws`, notifications),
 * and only after the commit that changed the result.
 */
final class DrawsResultsUpdated implements ShouldBroadcast
{
    use BroadcastsOnNotificationsLane;
    use Dispatchable;

    /**
     * @return list<Channel>
     */
    public function broadcastOn(): array
    {
        return [new Channel('draws')];
    }

    public function broadcastAs(): string
    {
        return 'draws.results.updated';
    }

    /**
     * @return array<string, string>
     */
    public function broadcastWith(): array
    {
        return ['at' => now()->toIso8601String()];
    }
}
