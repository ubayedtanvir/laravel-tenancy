<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures\Queues;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Post;

/**
 * Carries a tenant-scoped model, so it is serialized and restored by key.
 */
final class TouchPostJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public Post $post) {}

    public function handle(): void
    {
        $title = $this->post->getAttribute('title');

        $this->post->update(['title' => (\is_string($title) ? $title : '').'-touched']);
    }
}
