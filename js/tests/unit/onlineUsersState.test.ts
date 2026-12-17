import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import { OnlineUsersState } from '../../src/common/onlineUsersState';

beforeAll(() => bootstrapForum());

/**
 * `OnlineUsersState` decides *when to ask the server again*; the server stays the
 * only source of truth for who is online. So these tests are about timing and
 * bookkeeping: what is requested, when, how often, and what is done with the answer.
 *
 * Time is faked, so "31 seconds later" costs nothing, and each test gets a fresh
 * instance (the default export is one shared instance for the page).
 */
describe('OnlineUsersState', () => {
  let state: OnlineUsersState;
  let request: any;
  let pushPayload: any;

  /** What `app.request` resolves with, per call. */
  let respond: (options: any) => Promise<any>;

  const narrowed = { include: 'onlineUsers', fields: { forums: 'onlineUsers,totalOnlineUsers,canViewOnlineUsersWidget' } };

  const setVisibility = (value: DocumentVisibilityState) => {
    jest.spyOn(document, 'visibilityState', 'get').mockReturnValue(value);
    document.dispatchEvent(new Event('visibilitychange'));
  };

  const advance = (ms: number) => jest.advanceTimersByTimeAsync(ms);

  /** A request that has been made, with the params it carried. */
  const params = (call = 0) => request.mock.calls[call][0].params;

  beforeAll(() => {
    app.boot();
    app.forum.pushAttributes({ apiUrl: 'https://forum.test/api' });
  });

  beforeEach(() => {
    jest.useFakeTimers({ now: 1_000_000 });

    // The refetch delay is 2 seconds plus a random spread of up to 3. Unpinned, what these
    // tests see depends on the draw: an event 1.5s before the request starts is "covered" if
    // the request is 4s out and "not yet" if it is 2.5s out. So every test gets the middle of
    // the range (3.5s), and the few that are about an edge pin the edge they mean.
    jest.spyOn(Math, 'random').mockReturnValue(0.5);

    respond = async () => ({ data: {} });

    request = jest.spyOn(app, 'request').mockImplementation(((options: any) => respond(options)) as any);
    pushPayload = jest.spyOn(app.store, 'pushPayload').mockImplementation((() => ({})) as any);

    state = new OnlineUsersState();
  });

  afterEach(() => {
    // Stop listening for visibility changes: the document outlives the test.
    while ((state as any).mounted > 0) state.widgetRemoved();

    jest.restoreAllMocks();
    jest.useRealTimers();
  });

  describe('when a widget mounts', () => {
    it('does not refetch data that has just been loaded', async () => {
      state.widgetCreated();
      await advance(0);

      expect(request).not.toHaveBeenCalled();
    });

    it('refetches through the normal cache once the data is more than 30 seconds old', async () => {
      await advance(31_000);

      state.widgetCreated();
      await advance(0);

      expect(request).toHaveBeenCalledTimes(1);
      expect(params()).toEqual(narrowed);
      expect(pushPayload).toHaveBeenCalledTimes(1);
    });

    it('catches up when the user navigates away and comes back later', async () => {
      state.widgetCreated();
      state.widgetRemoved();

      await advance(31_000);

      state.widgetCreated();
      await advance(0);

      expect(request).toHaveBeenCalledTimes(1);
    });

    it('asks the server to skip its cache when a presence event arrived while the widget was away', async () => {
      state.presenceChanged();
      await advance(10_000);

      // Nothing on screen to update, so nothing was asked.
      expect(request).not.toHaveBeenCalled();

      state.widgetCreated();
      await advance(0);

      expect(request).toHaveBeenCalledTimes(1);
      expect(params()).toEqual({ ...narrowed, onlineUsersFresh: 1 });
    });
  });

  describe('presence events while a widget is mounted', () => {
    it('are coalesced into one request, asking the server to skip its cache', async () => {
      state.widgetCreated();

      state.presenceChanged();
      await advance(500);
      state.presenceChanged();
      await advance(500);
      state.presenceChanged();

      expect(request).not.toHaveBeenCalled();

      await advance(6_000);

      expect(request).toHaveBeenCalledTimes(1);
      expect(params()).toEqual({ ...narrowed, onlineUsersFresh: 1 });
    });

    it('never trigger a refetch sooner than 2 seconds after the event', async () => {
      // Pin the spread to nothing, so this tests the floor, which is what the server's
      // 2 second window depends on.
      (Math.random as any).mockReturnValue(0);

      state.widgetCreated();
      state.presenceChanged();

      // The server answers fresh requests from a 2 second window; a refetch earlier than
      // that could land in a window that began before the event.
      await advance(1_999);

      expect(request).not.toHaveBeenCalled();
    });

    it('do not starve the refetch when they keep coming', async () => {
      state.widgetCreated();

      for (let i = 0; i < 20; i++) {
        state.presenceChanged();
        await advance(1_000);
      }

      expect(request.mock.calls.length).toBeGreaterThanOrEqual(3);
    });

    it('stay pending when the widget goes away before the refetch, and are not requested while it is gone', async () => {
      state.widgetCreated();
      state.presenceChanged();
      state.widgetRemoved();

      await advance(10_000);

      expect(request).not.toHaveBeenCalled();
      expect(state.isStale()).toBe(true);
    });

    it('from less than 2 seconds before a refetch started are not counted as covered by it either', async () => {
      // The server answers fresh requests from a 2 second window, so an answer can be up
      // to that much older than the request that fetched it. An event that close to the
      // start may not be in it.
      (Math.random as any).mockReturnValue(0);

      state.widgetCreated();
      state.presenceChanged(); // t = 0: the refetch is armed for t = 2s

      await advance(1_500);
      state.presenceChanged(); // t = 1.5s: 0.5s before the request starts

      await advance(500); // t = 2s: the request is made and answered
      expect(request).toHaveBeenCalledTimes(1);

      // The first event is covered; the second may not be, and stays pending.
      expect(state.isStale()).toBe(true);

      await advance(6_000);

      expect(request).toHaveBeenCalledTimes(2);
    });

    it('that arrive after a refetch has started are not counted as covered by it', async () => {
      let finish!: (payload: any) => void;
      respond = () => new Promise((resolve) => (finish = resolve));

      state.widgetCreated();
      state.presenceChanged();

      await advance(5_000); // the timer fires and the request is in flight
      expect(request).toHaveBeenCalledTimes(1);

      await advance(100);
      state.presenceChanged(); // arrives after the request started, so it may have missed it

      respond = async () => ({ data: {} });
      finish({ data: {} });
      await advance(0);

      // Still pending, and gets a refetch of its own.
      expect(state.isStale()).toBe(true);

      await advance(6_000);

      expect(request).toHaveBeenCalledTimes(2);
    });
  });

  describe('while a widget stays on screen', () => {
    it('refetches periodically, through the normal cache', async () => {
      state.widgetCreated();

      await advance(44_000);
      expect(request).not.toHaveBeenCalled();

      await advance(1_000);
      expect(request).toHaveBeenCalledTimes(1);
      expect(params()).toEqual(narrowed);

      await advance(45_000);
      expect(request).toHaveBeenCalledTimes(2);
    });

    it('keeps trying after a failure', async () => {
      respond = async () => {
        throw new Error('offline');
      };

      state.widgetCreated();
      await advance(90_000);

      expect(request).toHaveBeenCalledTimes(2);
    });

    it('does not double up when something else has just refetched', async () => {
      state.widgetCreated();
      await advance(40_000);
      state.presenceChanged();
      await advance(3_500);
      expect(request).toHaveBeenCalledTimes(1);

      await advance(44_000);
      expect(request).toHaveBeenCalledTimes(1);

      await advance(1_000);
      expect(request).toHaveBeenCalledTimes(2);
    });

    it('is not put off by switching tabs, or by leaving the page and coming back', async () => {
      state.widgetCreated();
      await advance(29_000);
      setVisibility('visible');
      await advance(16_000);
      expect(request).toHaveBeenCalledTimes(1);

      await advance(29_000);
      state.widgetRemoved();
      state.widgetCreated();
      await advance(16_000);
      expect(request).toHaveBeenCalledTimes(2);
    });

    it('spreads the refetches out', async () => {
      (Math.random as any).mockReturnValue(0.99);
      state.widgetCreated();
      await advance(49_000);
      expect(request).not.toHaveBeenCalled();

      await advance(1_000);
      expect(request).toHaveBeenCalledTimes(1);
    });

    it('stops when the last widget goes away', async () => {
      state.widgetCreated();
      state.widgetCreated();
      state.widgetRemoved();
      await advance(45_000);
      expect(request).toHaveBeenCalledTimes(1);

      state.widgetRemoved();
      await advance(200_000);
      setVisibility('visible');
      await advance(0);
      expect(request).toHaveBeenCalledTimes(1);
    });

    it('leaves the refetch to a presence event that is already waiting for its own', async () => {
      state.widgetCreated();
      await advance(44_000);
      state.presenceChanged();

      await advance(3_499); // past the periodic refetch, due at 45s
      expect(request).not.toHaveBeenCalled();

      await advance(1);
      expect(request).toHaveBeenCalledTimes(1);

      await advance(45_000);
      expect(request).toHaveBeenCalledTimes(2);
    });

    it('asks nothing for presence events while the tab is hidden, and catches up once when it is shown', async () => {
      state.widgetCreated();
      state.presenceChanged(); // its refetch is due after the tab is hidden
      await advance(1_000);
      setVisibility('hidden');
      await advance(10_000);
      state.presenceChanged();
      await advance(10_000);
      expect(request).not.toHaveBeenCalled();

      setVisibility('visible');
      await advance(5_000);
      expect(request).toHaveBeenCalledTimes(1);
      expect(params()).toEqual({ ...narrowed, onlineUsersFresh: 1 });
    });

    it('asks nothing while the tab is hidden, and catches up when it is shown again', async () => {
      state.widgetCreated();
      setVisibility('hidden');
      await advance(200_000);
      expect(request).not.toHaveBeenCalled();

      setVisibility('visible');
      await advance(0);
      expect(request).toHaveBeenCalledTimes(1);

      await advance(45_000);
      expect(request).toHaveBeenCalledTimes(2);
    });
  });

  describe('a background refetch', () => {
    it('is silent when it fails, and keeps the list stale so the next mount tries again', async () => {
      respond = async () => {
        throw new Error('offline');
      };

      await advance(31_000);
      state.widgetCreated();
      await advance(0);

      expect(request).toHaveBeenCalledTimes(1);

      // A handler that returns anything but `false` keeps core's default alert away.
      const { errorHandler } = request.mock.calls[0][0];
      expect(typeof errorHandler).toBe('function');
      expect(errorHandler()).toBeUndefined();

      expect(state.isStale()).toBe(true);

      respond = async () => ({ data: {} });
      state.widgetRemoved();
      state.widgetCreated();
      await advance(0);

      expect(request).toHaveBeenCalledTimes(2);
      expect(state.isStale()).toBe(false);
    });

    it('is dropped when an older request resolves after a newer one has landed', async () => {
      const resolvers: ((payload: any) => void)[] = [];
      respond = () => new Promise((resolve) => resolvers.push(resolve));

      await advance(31_000);
      state.widgetCreated(); // request 1
      state.widgetRemoved();
      await advance(31_000);
      state.widgetCreated(); // request 2

      resolvers[1]({ n: 'newer' });
      await advance(0);
      resolvers[0]({ n: 'older' });
      await advance(0);

      expect(pushPayload.mock.calls.map((call: any[]) => call[0])).toEqual([{ n: 'newer' }]);
    });
  });

  describe('first mount', () => {
    it('is announced once, and immediately to anyone who asks after it', () => {
      let calls = 0;

      state.onFirstMount(() => calls++);
      expect(state.wanted).toBe(false);

      state.widgetCreated();
      state.widgetRemoved();
      state.widgetCreated();

      expect(calls).toBe(1);
      expect(state.wanted).toBe(true);

      state.onFirstMount(() => calls++);
      expect(calls).toBe(2);
    });
  });
});
