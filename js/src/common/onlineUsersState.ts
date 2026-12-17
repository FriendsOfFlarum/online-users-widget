import app from 'flarum/common/app';

/**
 * A widget that comes into view refetches when the data on the page is older than this.
 * It matches the default `cache_ttl`: asking sooner would mostly get the same
 * cached answer back.
 */
const STALE_AFTER = 30_000;

/**
 * Delay between refetches while a widget is on screen. The random spread lets tabs that
 * refetched together after a presence event drift apart again.
 *
 * The request also keeps this member online for others. Core saves `last_seen_at` at
 * most every 180s, so the longest delay must fit between that and the server's
 * `UserRepository::MIN_LAST_SEEN_INTERVAL` (240s).
 */
const REFRESH_EVERY = 40_000;
const REFRESH_SPREAD = 10_000;

/**
 * Delay between a presence event and the refetch it triggers: a random value in
 * [MIN_DELAY, MIN_DELAY + SPREAD). The random part stops every subscriber asking
 * in the same instant. MIN_DELAY must not be shorter than the server's
 * `UserRepository::FRESH_WINDOW` (2s): a refetch is then always at least one
 * window after the event, so the answer it gets was computed after the event.
 */
const MIN_DELAY = 2_000;
const SPREAD = 3_000;

/**
 * Keeps the online users list on the forum model up to date.
 *
 * The server is the single source of truth. This only decides *when to ask it
 * again*, and a list is out of date when either
 *
 * - it was fetched more than {@link STALE_AFTER} ago, which covers navigating away
 *   and coming back, or
 * - a presence event said it has probably changed and it has not been refetched
 *   since. Events only count while a widget is mounted; one that arrives while the
 *   widget is off screen stays pending, and the refetch happens when it returns.
 *
 * While it stays on screen it is also refetched periodically: people dropping off raise
 * no event, and without realtime nothing does. A hidden tab asks nothing until it is shown.
 */
export class OnlineUsersState {
  protected fetchedAt = Date.now();

  /** Widgets currently on screen. */
  protected mounted = 0;
  protected hasBeenMounted = false;
  protected firstMountCallbacks: (() => void)[] = [];

  /** When each presence event not yet reflected in the list arrived. */
  protected pendingEvents: number[] = [];
  protected timer: ReturnType<typeof setTimeout> | null = null;

  protected periodicTimer: ReturnType<typeof setTimeout> | null = null;

  protected onVisibilityChange = (): void => {
    if (document.visibilityState === 'visible') this.catchUp();
  };

  /** Request ordering: a response is dropped if a later request already landed. */
  protected started = 0;
  protected applied = 0;

  /**
   * Whether a widget has ever mounted. Realtime uses this to join the presence
   * channel only once there is something to keep up to date.
   */
  get wanted(): boolean {
    return this.hasBeenMounted;
  }

  /**
   * Run `callback` when the first widget mounts (immediately if one already has).
   */
  onFirstMount(callback: () => void): void {
    if (this.hasBeenMounted) {
      callback();
    } else {
      this.firstMountCallbacks.push(callback);
    }
  }

  /**
   * Called when an online users widget mounts. Navigating back to a page that
   * shows it lands here, which is what makes it catch up.
   */
  widgetCreated(): void {
    this.mounted++;

    if (!this.hasBeenMounted) {
      this.hasBeenMounted = true;
      this.firstMountCallbacks.splice(0).forEach((callback) => callback());
    }

    if (this.mounted === 1) document.addEventListener('visibilitychange', this.onVisibilityChange);

    this.catchUp();
  }

  widgetRemoved(): void {
    this.mounted = Math.max(0, this.mounted - 1);

    // Nothing is on screen to update. Pending events are kept, so the refetch
    // happens when a widget next mounts.
    if (this.mounted === 0) {
      document.removeEventListener('visibilitychange', this.onVisibilityChange);

      if (this.timer !== null) clearTimeout(this.timer);
      if (this.periodicTimer !== null) clearTimeout(this.periodicTimer);
      this.timer = null;
      this.periodicTimer = null;
    }
  }

  protected catchUp(): void {
    // A refetch is already on its way.
    if (this.timer !== null) return;

    if (this.isStale()) {
      // Events that arrived while the widget was away mean the cached answer is
      // suspect, so skip it; otherwise the normal cache is fine.
      this.refresh(this.pendingEvents.length > 0);
    } else if (this.periodicTimer === null) {
      this.schedulePeriodicRefresh(Date.now() - this.fetchedAt);
    }
  }

  protected schedulePeriodicRefresh(elapsed = 0): void {
    if (this.periodicTimer !== null) clearTimeout(this.periodicTimer);
    this.periodicTimer = null;

    if (this.mounted === 0) return;

    this.periodicTimer = setTimeout(
      () => {
        this.periodicTimer = null;

        // A waiting presence refetch does the job, and must not happen any sooner.
        if (this.timer === null && document.visibilityState === 'visible') this.refresh(this.pendingEvents.length > 0);
      },
      REFRESH_EVERY + Math.random() * REFRESH_SPREAD - elapsed
    );
  }

  /**
   * Presence says someone joined (or the socket reconnected and events may have
   * been missed): the list has probably changed.
   *
   * Coalesced rather than debounced. A trailing debounce restarts on every event,
   * so steady churn would keep postponing the refetch indefinitely; here the first
   * event arms the timer and later ones ride on it.
   */
  presenceChanged(): void {
    this.pendingEvents.push(Date.now());

    if (this.mounted > 0) this.scheduleRefresh();
  }

  isStale(): boolean {
    return this.pendingEvents.length > 0 || Date.now() - this.fetchedAt > STALE_AFTER;
  }

  protected scheduleRefresh(): void {
    if (this.timer !== null || document.visibilityState !== 'visible') return;

    this.timer = setTimeout(
      () => {
        this.timer = null;

        if (document.visibilityState === 'visible') this.refresh(true);
      },
      MIN_DELAY + Math.random() * SPREAD
    );
  }

  /**
   * Refetch the forum resource, which carries `onlineUsers` and
   * `totalOnlineUsers`.
   *
   * `store.find('forum')` cannot be used: it would build `apiUrl + '/forum'`,
   * whereas the forum resource is served from the API root. Pushing the payload
   * replaces the `onlineUsers` relationship wholesale rather than merging into
   * it, so users correctly disappear once the server stops returning them.
   *
   * `include` and `fields` are narrowed so the server works out only the online users,
   * not everything else that extensions add to the forum resource. The permission is
   * there so that a widget whose viewer loses it goes away. The users are not narrowed,
   * as they end up in the store that the rest of the page uses.
   *
   * This runs in the background, so a failure is swallowed rather than alerting
   * the user about something they did not ask for; the list simply stays as it
   * was and is still considered stale, so the next refetch tries again.
   *
   * @param fresh ask the server to skip its cached answer; see
   *              `UserRepository::FRESH_WINDOW`.
   */
  async refresh(fresh: boolean): Promise<void> {
    const startedAt = Date.now();
    const token = ++this.started;

    this.schedulePeriodicRefresh();

    try {
      const payload = await app.request<any>({
        method: 'GET',
        url: app.forum.attribute<string>('apiUrl') + '/',
        params: {
          include: 'onlineUsers',
          fields: { forums: 'onlineUsers,totalOnlineUsers,canViewOnlineUsersWidget' },
          ...(fresh ? { onlineUsersFresh: 1 } : {}),
        },
        errorHandler: () => {},
      });

      // A slower, older request resolving after a newer one has landed would
      // overwrite newer data with older.
      if (token < this.applied) return;
      this.applied = token;

      app.store.pushPayload(payload);

      this.fetchedAt = Date.now();

      // Only events at least a window old are known to be in this answer; later
      // ones may have missed it and stay pending for another refetch.
      this.pendingEvents = this.pendingEvents.filter((arrivedAt) => arrivedAt > startedAt - MIN_DELAY);

      m.redraw();

      if (this.pendingEvents.length > 0 && this.mounted > 0) this.scheduleRefresh();
    } catch {
      // See above.
    }
  }
}

// Bound to a name before exporting: flarum-webpack-config's autoExportLoader
// reads the identifier following the default-export keyword to register the
// module, so exporting `new …` inline breaks the build. It scans the whole file
// including comments, so do not write that keyword pair in one.
const onlineUsersState = new OnlineUsersState();

export default onlineUsersState;
