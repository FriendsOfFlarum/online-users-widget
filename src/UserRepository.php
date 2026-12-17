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
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use FoF\ForumWidgets\SafeCacheRepositoryAdapter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Builder;

class UserRepository
{
    public const DEFAULT_MAX_USERS = 15;
    public const DEFAULT_CACHE_TTL = 30;
    public const DEFAULT_LAST_SEEN_INTERVAL = 5;

    /**
     * Minutes. Core saves `last_seen_at` at most every 3 (`User::LAST_SEEN_UPDATE_DIFF`),
     * so with a shorter interval people would drop off while they are active. The
     * refetch of an open widget (`REFRESH_EVERY` in onlineUsersState.ts) has to fit
     * in what is left.
     */
    public const MIN_LAST_SEEN_INTERVAL = 4;

    /**
     * Seconds that fresh requests share one cache entry for.
     *
     * Deliberately no longer than the client's minimum delay between a realtime
     * event and the refetch it triggers (`MIN_DELAY` in onlineUsersState.ts): a
     * refetch is then always at least one window after the event, so the entry
     * it lands on was computed after the event rather than before it.
     */
    public const FRESH_WINDOW = 2;

    /**
     * @var array<callable(User): string>
     */
    protected static array $cacheKeyParameters = [];

    public static function addCacheKeyParameter(callable $parameter): void
    {
        static::$cacheKeyParameters[] = $parameter;
    }

    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected SafeCacheRepositoryAdapter $cache,
        protected Repository $store,
        protected ConnectedUsers $connected
    ) {
    }

    /**
     * An integer setting, falling back to its default when it is blank or not a
     * number (an admin clearing the field stores ''), and never below `$min`.
     */
    protected function intSetting(string $key, int $default, int $min): int
    {
        $value = $this->settings->get($key);

        return is_numeric($value) ? max($min, (int) $value) : $default;
    }

    /**
     * Which users the actor can see, as far as the cached result is concerned.
     *
     * Core's user visibility scope shows everyone to anyone who can `viewForum`.
     * Without it a guest sees nobody and a member sees only themselves, so the
     * visible set is then specific to the actor and cannot be shared.
     */
    protected function visibilityScope(User $actor): string
    {
        if ($actor->can('viewForum')) {
            return 'forum';
        }

        return $actor->isGuest() ? 'none' : 'self-'.$actor->id;
    }

    protected function cacheKey(User $actor, int $limit, int $ttl, int $interval, bool $fresh): string
    {
        $params = [
            $this->visibilityScope($actor),
            // Fresh requests skip the normal entry, which may be up to `cache_ttl`
            // old, but not the cache: they share a short window, so a burst of them
            // — every subscriber reacting to one event, or a client hammering the
            // marker — costs one query per window rather than one each.
            $fresh ? 'fresh-'.intdiv(Carbon::now()->getTimestamp(), self::FRESH_WINDOW) : 'normal',
            $actor->hasPermission('user.viewLastSeenAt') ? 'high-access' : 'low-access',
            $limit,
            $ttl,
            $interval,
        ];

        foreach (static::$cacheKeyParameters as $parameter) {
            $params[] = $parameter($actor);
        }

        return 'fof-online-users-widget.users-'.md5(implode('-', $params));
    }

    /**
     * Resolve the users to show as online, plus the total before the
     * `max_users` cap is applied.
     *
     * "Online" means seen within `last_seen_interval`: by making a request
     * (`last_seen_at`) or, with realtime, by holding a connection. The latter is
     * asked of realtime's own per-member channels rather than of the
     * `presence-online` roster, which only has those who may see the widget.
     *
     * @param bool $fresh Bypass the normal cache entry; see {@see FRESH_WINDOW}.
     *
     * @return array{users: int[], count: int}
     */
    public function getOnlineUserIds(User $actor, bool $fresh = false): array
    {
        $limit = $this->intSetting('fof-online-users-widget.max_users', self::DEFAULT_MAX_USERS, 1);
        $ttl = $this->intSetting('fof-online-users-widget.cache_ttl', self::DEFAULT_CACHE_TTL, 0);
        $interval = $this->interval();

        // The adapter returns null, without running the callback, when it cannot
        // cache (storage/cache not writable). That is a cache miss, not "nobody
        // is online".
        return $this->cache->remember(
            $this->cacheKey($actor, $limit, $ttl, $interval, $fresh),
            $ttl,
            function () use ($actor, $limit, $ttl, $interval, $fresh) {
                $online = $this->queryOnlineUserIds($actor, $limit);

                // Or reloading the page would go back to an older list than the one
                // the fresh request put on screen.
                if ($fresh) {
                    $this->store->put($this->cacheKey($actor, $limit, $ttl, $interval, false), $online, $ttl);
                }

                return $online;
            }
        ) ?? $this->queryOnlineUserIds($actor, $limit);
    }

    protected function interval(): int
    {
        return $this->intSetting('fof-online-users-widget.last_seen_interval', self::DEFAULT_LAST_SEEN_INTERVAL, self::MIN_LAST_SEEN_INTERVAL);
    }

    protected function onlineSince(): Carbon
    {
        return Carbon::now()->subMinutes($this->interval());
    }

    public function rememberConnected(): void
    {
        $this->connected->snapshot($this->onlineSince());
    }

    /**
     * @return array{users: int[], count: int}
     */
    protected function queryOnlineUserIds(User $actor, int $limit): array
    {
        $since = $this->onlineSince();
        // Where an actor sees at most themselves, the request they are making is enough.
        $connected = $this->visibilityScope($actor) === 'forum' ? $this->connected->since($since) : [];

        $query = User::query()
            ->whereVisibleTo($actor)
            ->where(function (Builder $query) use ($since, $connected) {
                $query->where('last_seen_at', '>', $since);

                if ($connected) {
                    $query->orWhereIntegerInRaw('id', $connected);
                }
            });

        // user.viewLastSeenAt is a permission that allows viewing online state
        // regardless of the privacy preference not to be shown. Applied in SQL
        // so that the count and the list agree — counting before filtering
        // would let a viewer infer how many users had opted out.
        if (! $actor->hasPermission('user.viewLastSeenAt')) {
            $this->whereDisclosesOnline($query);
        }

        $count = $query->count();

        return [
            // Not by `last_seen_at`: anyone's click would then push someone else out
            // of a capped list.
            'users' => $query->orderBy('username')->limit($limit)->pluck('id')->all(),
            'count' => $count,
        ];
    }

    /**
     * Restrict to users who disclose their online status.
     *
     * `discloseOnline` defaults to true and is only persisted once the user
     * changes it, so "disclosed" covers a NULL preferences column, a
     * preferences object without the key, and the key set to true. Only an
     * explicit false opts out.
     *
     * Expressed with Laravel's JSON operators rather than raw SQL so it holds
     * on all four drivers core supports — `preferences` is a native JSON
     * column, so `->` translates per-grammar.
     */
    protected function whereDisclosesOnline(Builder $query): void
    {
        $query->where(function (Builder $query) {
            $query
                ->whereNull('preferences')
                ->orWhereNull('preferences->discloseOnline')
                ->orWhere('preferences->discloseOnline', true);
        });
    }

    /**
     * @return array{users: User[], count: int}
     */
    public function getOnlineUsers(User $actor, bool $fresh = false): array
    {
        $online = $this->getOnlineUserIds($actor, $fresh);

        if (empty($online['users'])) {
            return ['users' => [], 'count' => $online['count']];
        }

        // Re-checked against the visibility scope rather than trusting the
        // cached ids, so a visibility change takes effect immediately instead of
        // after cache_ttl.
        $visible = User::query()
            ->whereVisibleTo($actor)
            ->whereIn('id', $online['users'])
            // Permission checks in the users' own fields read them, one user at a time.
            ->with('groups')
            ->get()
            ->keyBy('id');

        $users = [];

        // `whereIn` returns rows in whatever order the database likes; restore
        // the order the ids were ranked in.
        foreach ($online['users'] as $id) {
            if ($user = $visible->get($id)) {
                $users[] = $user;
            }
        }

        return ['users' => $users, 'count' => $online['count']];
    }
}
