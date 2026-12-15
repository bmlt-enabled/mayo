/**
 * Tests for how the event details page picks its REST request (issue #359).
 */
import { getEventRequest } from '../EventDetails';

const makeRoot = (dataset) => {
    const root = document.createElement('div');
    Object.entries(dataset).forEach(([key, value]) => {
        root.dataset[key] = value;
    });
    return root;
};

describe('getEventRequest', () => {
    it('loads a published event by ID without sending the nonce', () => {
        const root = makeRoot({ eventId: '42', preview: '0' });

        expect(getEventRequest(root, '/mayo/monthly-meeting/')).toEqual({
            endpoint: '/event-by-id/42',
            options: {},
        });
    });

    it('loads a Pending Review preview by ID and sends the nonce', () => {
        const root = makeRoot({ eventId: '123', preview: '1' });

        // ?post_type=mayo_event&p=123&preview=true has no slug in the path.
        expect(getEventRequest(root, '/')).toEqual({
            endpoint: '/event-by-id/123',
            options: { authenticated: true },
        });
    });

    it('falls back to the slug in a /mayo/<slug>/ path when no ID is given', () => {
        expect(getEventRequest(makeRoot({}), '/mayo/monthly-meeting/')).toEqual({
            endpoint: '/event/monthly-meeting',
            options: {},
        });
        expect(getEventRequest(null, '/mayo/monthly-meeting')).toEqual({
            endpoint: '/event/monthly-meeting',
            options: {},
        });
    });

    it('ignores an empty or invalid ID', () => {
        expect(getEventRequest(makeRoot({ eventId: '0' }), '/mayo/x/').endpoint).toBe('/event/x');
        expect(getEventRequest(makeRoot({ eventId: 'abc' }), '/mayo/x/').endpoint).toBe('/event/x');
    });

    it('forwards a ?date= occurrence to the API (#351)', () => {
        const root = makeRoot({ eventId: '42', preview: '0' });

        expect(getEventRequest(root, '/mayo/weekly/', '?date=2026-03-12').endpoint)
            .toBe('/event-by-id/42?date=2026-03-12');
        expect(getEventRequest(makeRoot({}), '/mayo/weekly/', '?foo=1&date=2026-03-12').endpoint)
            .toBe('/event/weekly?date=2026-03-12');
    });

    it('ignores a malformed ?date=', () => {
        const root = makeRoot({ eventId: '42', preview: '0' });

        expect(getEventRequest(root, '/', '?date=next-week').endpoint).toBe('/event-by-id/42');
        expect(getEventRequest(root, '/', '?date=2026-03-12%26x%3D1').endpoint).toBe('/event-by-id/42');
        expect(getEventRequest(root, '/', '').endpoint).toBe('/event-by-id/42');
    });

    it('returns null when there is neither an ID nor a slug', () => {
        expect(getEventRequest(makeRoot({}), '/')).toBeNull();
    });
});
