/**
 * The event list sends a shortcode status token only for the status that
 * shortcode configured. A different page URL status is forwarded on its own.
 */
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import EventList from '../EventList';
import { apiFetch } from '../../../util';

jest.mock('../../../util', () => ({
    ...jest.requireActual('../../../util'),
    apiFetch: jest.fn(),
}));

jest.mock('../../providers/EventProvider', () => ({
    useEventProvider: () => ({ updateExternalServiceBodies: jest.fn() }),
}));

jest.mock('../CalendarView', () => () => null);
jest.mock('../EventFilters', () => () => null);
jest.mock('../cards/EventCard', () => () => null);

const requestParams = (prefix) => apiFetch.mock.calls
    .map(([url]) => url)
    .filter((url) => url.startsWith(prefix))
    .map((url) => new URLSearchParams(url.split('?')[1]));

describe('EventList status requests', () => {
    let container;
    let root;

    beforeAll(() => {
        global.IS_REACT_ACT_ENVIRONMENT = true;
    });

    beforeEach(() => {
        window.IntersectionObserver = class {
            observe() {}
            unobserve() {}
            disconnect() {}
        };
        window.history.replaceState({}, '', '/');
        jest.spyOn(console, 'error').mockImplementation(() => {});

        apiFetch.mockImplementation(async (url) => {
            if (url.startsWith('/events/facets')) {
                return { event_types: [], service_bodies: [], categories: [], tags: [] };
            }
            return { events: [], sources: [], pagination: { current_page: 1, total_pages: 1 } };
        });

        container = document.createElement('div');
        document.body.appendChild(container);
        root = createRoot(container);
    });

    afterEach(async () => {
        await act(async () => {
            root.unmount();
        });
        container.remove();
        jest.restoreAllMocks();
        apiFetch.mockReset();
    });

    const mount = async (settings) => {
        await act(async () => {
            root.render(<EventList settings={{ infiniteScroll: false, ...settings }} />);
        });
    };

    const expectStatus = (status, token) => {
        const lists = requestParams('/events?');
        const facets = requestParams('/events/facets?');
        expect(lists.length).toBeGreaterThan(0);
        expect(facets.length).toBeGreaterThan(0);

        [...lists, ...facets].forEach((params) => {
            expect(params.get('status')).toBe(status);
            if (token) {
                expect(params.get('status_token')).toBe(token);
            } else {
                expect(params.has('status_token')).toBe(false);
            }
        });
    };

    it('sends the shortcode status and its token', async () => {
        await mount({ status: 'pending', statusToken: 'pending-token' });
        expectStatus('pending', 'pending-token');
    });

    it('keeps the token when the page URL repeats the configured status', async () => {
        window.history.replaceState({}, '', '/?status=Pending');
        await mount({ status: 'pending', statusToken: 'pending-token' });
        expectStatus('pending', 'pending-token');
    });

    it('does not attach the shortcode token to a different page URL status', async () => {
        window.history.replaceState({}, '', '/?status=draft');
        await mount({ status: 'pending', statusToken: 'pending-token' });
        expectStatus('draft', '');
    });

    it('forwards a page URL status without a token when the list is published', async () => {
        window.history.replaceState({}, '', '/?status=publish,pending');
        await mount({ status: 'publish' });
        expectStatus('publish,pending', '');
    });
});
