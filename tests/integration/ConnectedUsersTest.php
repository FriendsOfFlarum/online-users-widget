<?php

/*
 * This file is part of fof/online-users-widget.
 *
 * Copyright (c) 2021 Friends of Flarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\OnlineUsers\Tests\integration;

use Carbon\Carbon;
use Flarum\Foundation\Event\ClearingCache;
use Flarum\Realtime\Websocket\PusherClientFactory;
use Flarum\User\User;
use FoF\OnlineUsers\ConnectedUsers;
use FoF\OnlineUsers\Tests\Support\FakeCacheAdapter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Pusher\Pusher;
use RuntimeException;

/**
 * An idle tab can hold a connection open for hours without making a request.
 */
class ConnectedUsersTest extends OnlineUsersTestCase
{
    protected int $asked = 0;

    /** @var int[]|null null when the websocket server cannot be reached */
    protected ?array $connected = [];

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function withRealtime(): void
    {
        $this->extension('flarum-realtime');
        $this->fakeWebsocketServer();
    }

    protected function fakeWebsocketServer(): void
    {
        $pusher = $this->createStub(Pusher::class);
        $pusher->method('getChannels')->willReturnCallback(function () {
            $this->asked++;

            if ($this->connected === null) {
                throw new RuntimeException('unreachable');
            }

            return (object) ['channels' => array_fill_keys(array_map(fn (int $id) => "private-user=$id", $this->connected), (object) [])];
        });

        $container = $this->app()->getContainer();
        $container->instance(Pusher::class, $pusher);
        // Realtime 2.1 has a second one, for calls made inside a request.
        $container->instance('flarum-realtime.pusher.inline', $pusher);
        $container->make(Repository::class)->clear();
    }

    protected function later(int $seconds): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
    }

    /**
     * A new adapter each time, so the list itself is never served from the cache.
     *
     * @return int[]
     */
    protected function listed(int $actor = 2): array
    {
        return $this->ids($this->repository(new FakeCacheAdapter())->getOnlineUsers($this->actor($actor))['users']);
    }

    protected function seed(): void
    {
        $this->prepareDatabase([User::class => [
            $this->user(2, null),
            $this->user(10, 1),
            $this->user(11, 60),
            $this->user(12, 60),
            $this->user(13, 60, ['preferences' => ['discloseOnline' => false]]),
        ]]);
    }

    public function test_a_connected_member_is_online_however_long_ago_they_were_seen()
    {
        $this->seed();
        $this->withRealtime();
        $this->connected = [11];

        $result = $this->repository()->getOnlineUsers($this->actor(2));

        $this->assertEquals([10, 11], $this->ids($result['users']));
        $this->assertEquals(2, $result['count']);
    }

    public function test_a_connected_member_who_opted_out_stays_hidden()
    {
        $this->seed();
        $this->withRealtime();
        $this->connected = [13];

        $this->assertEquals([10], $this->listed());
    }

    public function test_someone_who_may_only_see_themselves_is_not_shown_connected_members()
    {
        $this->prepareDatabase([User::class => [$this->user(2, 1), $this->user(11, 60)]]);
        $this->withRealtime();
        $this->makeForumPrivate();
        $this->connected = [2, 11];

        $this->assertEquals([2], $this->listed());
        $this->assertEquals(0, $this->asked, 'the answer could not add anyone');
    }

    public function test_a_member_who_disconnects_drops_off_after_the_interval()
    {
        Carbon::setTestNow('2026-01-01 12:00:00');
        $this->seed();
        $this->withRealtime();

        $this->connected = [11];
        $this->assertContains(11, $this->listed());

        $this->connected = [];
        $this->later(4 * 60);
        $this->assertContains(11, $this->listed());

        $this->later(61);
        $this->assertNotContains(11, $this->listed());
    }

    public function test_an_answer_is_reused_briefly()
    {
        Carbon::setTestNow('2026-01-01 12:00:00');
        $this->seed();
        $this->withRealtime();
        $this->connected = [11];

        $this->listed();
        $this->assertContains(11, $this->listed());
        $this->assertEquals(1, $this->asked);

        $this->later(ConnectedUsers::REUSE_FOR + 1);
        $this->listed();
        $this->assertEquals(2, $this->asked);
    }

    public function test_an_unreachable_server_is_left_alone_for_a_while_and_nobody_is_lost_meanwhile()
    {
        Carbon::setTestNow('2026-01-01 12:00:00');
        $this->seed();
        $this->withRealtime();

        $this->connected = [11];
        $this->listed();

        $this->connected = null;
        $this->later(ConnectedUsers::REUSE_FOR + 1);
        $this->assertContains(11, $this->listed());
        $this->later(ConnectedUsers::REUSE_FOR + 1);
        $this->assertContains(11, $this->listed());
        $this->assertEquals(2, $this->asked, 'asked once, then left alone');

        $this->later(ConnectedUsers::RETRY_AFTER);
        $this->connected = [12];
        $this->assertEquals([10, 11, 12], $this->listed());
    }

    public function test_a_server_that_never_answered_does_not_slow_down_later_requests()
    {
        $this->seed();
        $this->withRealtime();
        $this->connected = null;
        $this->listed();

        $start = microtime(true);
        $this->assertEquals([10], $this->listed());
        $this->assertLessThan(0.5, microtime(true) - $start, 'must not wait for an answer that is not coming');
    }

    public function test_a_request_waits_for_the_first_answer_rather_than_caching_a_list_without_it()
    {
        $this->seed();
        $this->withRealtime();

        // Another request has claimed the question, and answers on the third look.
        $cache = $this->createStub(Repository::class);
        $looks = 0;
        $cache->method('add')->willReturn(false);
        $cache->method('has')->willReturnCallback(function () use (&$looks) {
            return ++$looks >= 3;
        });
        $cache->method('get')->willReturnCallback(function () use (&$looks) {
            return $looks >= 3 ? [11 => Carbon::now()->getTimestamp()] : [];
        });

        $this->assertEquals([11], $this->connectedUsers($cache)->since(Carbon::now()->subMinutes(5)));
    }

    public function test_a_cache_entry_that_cannot_be_opened_does_not_break_the_page()
    {
        $this->seed();
        $this->withRealtime();

        // What the file store does when another system user owns the entry's directory.
        $cache = $this->createStub(Repository::class);
        $cache->method('add')->willThrowException(new \TypeError('flock(): Argument #1 ($stream) must be of type resource, false given'));

        $this->assertSame([], $this->connectedUsers($cache)->since(Carbon::now()->subMinutes(5)));
    }

    protected function connectedUsers(Repository $cache): ConnectedUsers
    {
        return $this->app()->getContainer()->makeWith(ConnectedUsers::class, ['cache' => $cache]);
    }

    public function test_clearing_the_cache_records_who_is_connected_before_the_server_restarts()
    {
        $this->seed();
        $this->withRealtime();
        $this->connected = [11];

        $container = $this->app()->getContainer();
        $container->make(Repository::class)->clear();
        $container->make(Dispatcher::class)->dispatch(new ClearingCache());

        // Restarting: nobody has reconnected yet.
        $this->connected = [];

        $this->assertContains(11, $this->listed());
    }

    public function test_clearing_the_cache_leaves_the_entries_that_requests_write_for_them_to_create()
    {
        $this->seed();
        $this->withRealtime();
        $this->connected = [11];

        $container = $this->app()->getContainer();
        $cache = $container->make(Repository::class);
        $container->make(Dispatcher::class)->dispatch(new ClearingCache());

        // Run as root, it would create files that the web server cannot write to.
        $this->assertFalse($cache->has('fof-online-users-widget.connected'));
        $this->assertFalse($cache->has('fof-online-users-widget.asking-connected'));
    }

    public function test_a_hanging_server_is_given_up_on_quickly_on_realtime_2_0()
    {
        $this->seed();
        $this->extension('flarum-realtime');

        // Accepts connections, but never answers.
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);

        $container = $this->app()->getContainer();
        $container->make(Repository::class)->clear();
        $container->offsetUnset('flarum-realtime.pusher.inline');
        $container->instance(Pusher::class, new Pusher('key', 'secret', '1', [
            'scheme' => 'http', 'host' => '127.0.0.1', 'port' => $port, 'timeout' => 3,
        ], PusherClientFactory::make(3)));

        $start = microtime(true);
        $this->assertEquals([10], $this->listed());
        $took = microtime(true) - $start;

        $this->assertNotFalse(@stream_socket_accept($server, 0), 'the server was asked');
        $this->assertLessThan(2, $took);
    }

    public function test_without_realtime_only_last_seen_counts_and_nothing_is_asked()
    {
        $this->seed();
        $this->fakeWebsocketServer();
        $this->connected = [11];

        $this->assertEquals([10], $this->listed());
        $this->assertEquals(0, $this->asked);
    }
}
