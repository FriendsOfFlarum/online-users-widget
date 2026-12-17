<?php

/*
 * This file is part of fof/online-users-widget.
 *
 * Copyright (c) 2021 Friends of Flarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\OnlineUsers;

use Carbon\Carbon;
use Flarum\Extension\ExtensionManager;
use Flarum\Realtime\Push\Audience;
use GuzzleHttp\Client;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Container\Container;
use Pusher\Pusher;
use Throwable;

use function FoF\ForumWidgets\Helper\fof_cache_is_writable;

/**
 * Members with a realtime connection open.
 *
 * An idle tab stays connected without making requests, so core's `last_seen_at` goes
 * stale while the member is still there, and is then updated for everyone at once when
 * the websocket server restarts and every tab reconnects. Holding a connection
 * therefore counts as being seen.
 */
class ConnectedUsers
{
    /**
     * Seconds to leave the websocket server alone after it failed to answer, as a
     * hanging one holds up the request that asks.
     */
    public const RETRY_AFTER = 60;

    /**
     * Seconds an answer is reused for. Whoever connects in the meantime is listed
     * anyway: connecting takes a request, so they were seen at most
     * `User::LAST_SEEN_UPDATE_DIFF` ago.
     */
    public const REUSE_FOR = 30;

    protected const SEEN = 'fof-online-users-widget.connected';
    protected const SNAPSHOT = 'fof-online-users-widget.connected-snapshot';
    protected const ASKING = 'fof-online-users-widget.asking-connected';

    /**
     * Realtime's client with a short timeout, for calls made inside a request. Named
     * here as its constant (`TerminateConnectionsJob::INLINE_CLIENT`) is new in 2.1.
     */
    protected const INLINE_CLIENT = 'flarum-realtime.pusher.inline';

    public function __construct(protected ExtensionManager $extensions, protected Container $container, protected Repository $cache)
    {
    }

    /**
     * Members known to have been connected after `$since`. Empty without realtime.
     *
     * @return int[]
     */
    public function since(Carbon $since): array
    {
        if (! $this->extensions->isEnabled('flarum-realtime') || ! fof_cache_is_writable()) {
            return [];
        }

        try {
            $seen = $this->cache->add(self::ASKING, true, self::RETRY_AFTER) ? $this->update($since) : $this->remembered();
        } catch (Throwable) {
            // The file store throws when it cannot open an entry, such as one in a
            // directory that another system user created.
            return [];
        }

        return array_keys(array_filter($seen, fn (int $at) => $at > $since->getTimestamp()));
    }

    /**
     * Keep who is connected now for later requests to start from.
     *
     * In an entry that they only read: this runs in `cache:clear`, often as a system
     * user whose files the web server cannot write to.
     */
    public function snapshot(Carbon $since): void
    {
        if (! fof_cache_is_writable() || ! ($connected = $this->ask())) {
            return;
        }

        $now = Carbon::now();

        try {
            $this->cache->put(self::SNAPSHOT, array_fill_keys($connected, $now->getTimestamp()), (int) $since->diffInSeconds($now, true));
        } catch (Throwable) {
            // Must not fail the cache clear.
        }
    }

    /**
     * @return array<int, int>
     */
    protected function known(): array
    {
        return $this->cache->get(self::SEEN, []) + $this->cache->get(self::SNAPSHOT, []);
    }

    /**
     * @return array<int, int> when each member was last known to be connected
     */
    protected function update(Carbon $since): array
    {
        $now = Carbon::now();
        $seen = $this->known();
        $connected = $this->ask();

        if ($connected !== null) {
            $seen = array_fill_keys($connected, $now->getTimestamp()) + array_filter($seen, fn (int $at) => $at > $since->getTimestamp());
        }

        // Also after a failure: its absence means the first answer is on its way.
        $this->cache->put(self::SEEN, $seen, (int) $since->diffInSeconds($now, true));

        if ($connected !== null) {
            $this->cache->put(self::ASKING, true, self::REUSE_FOR);
        }

        return $seen;
    }

    /**
     * Waits briefly for a first answer that is still on its way, or a list without the
     * connected members would be cached.
     *
     * @return array<int, int>
     */
    protected function remembered(): array
    {
        for ($i = 0; $i < 20 && ! $this->cache->has(self::SEEN); $i++) {
            usleep(50_000);
        }

        return $this->known();
    }

    /**
     * @return int[]|null null if the websocket server cannot be asked
     */
    protected function ask(): ?array
    {
        try {
            $pusher = $this->container->bound(self::INLINE_CLIENT)
                ? $this->container->make(self::INLINE_CLIENT)
                : $this->impatient($this->container->make(Pusher::class));

            return (new Audience($pusher))->connectedUserIds();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Realtime 2.0 only has a client for queued jobs, which retries: a server that
     * hangs would hold up the page for over 9 seconds.
     */
    protected function impatient(Pusher $pusher): Pusher
    {
        $settings = $pusher->getSettings();

        return new Pusher(
            $settings['auth_key'],
            $settings['secret'],
            $settings['app_id'],
            ['scheme' => $settings['scheme'], 'host' => $settings['host'], 'port' => $settings['port'], 'timeout' => 1],
            new Client(['timeout' => 1])
        );
    }
}
