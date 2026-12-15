/**
 * Tests for formatRecurringPattern's annual recurrence text. [#340]
 */
import { formatRecurringPattern, getEventLink } from '../util';

describe('formatRecurringPattern yearly', () => {
    it('describes a yearly pattern as annual', () => {
        expect(formatRecurringPattern({ type: 'yearly', interval: 1 }))
            .toBe('This event repeats annually');
    });

    it('describes a multi-year interval', () => {
        expect(formatRecurringPattern({ type: 'yearly', interval: 2 }))
            .toBe('This event repeats every 2 years');
    });

    it('appends the end date', () => {
        expect(formatRecurringPattern({ type: 'yearly', interval: 1, endDate: '2030-07-04' }))
            .toBe('This event repeats annually until 2030-07-04');
    });
});

describe('getEventLink', () => {
    const recurring = { type: 'weekly', interval: 1 };

    it('appends the occurrence date for recurring events', () => {
        const event = { link: 'https://x.test/event/a/', meta: { event_start_date: '2026-03-05', recurring_pattern: recurring } };
        expect(getEventLink(event)).toBe('https://x.test/event/a/?date=2026-03-05');
    });

    it('uses & when the link already has a query string', () => {
        const event = { link: 'https://x.test/?mayo_event=a', meta: { event_start_date: '2026-03-05', recurring_pattern: recurring } };
        expect(getEventLink(event)).toBe('https://x.test/?mayo_event=a&date=2026-03-05');
    });

    it('leaves non-recurring events unchanged', () => {
        const event = { link: 'https://x.test/event/a/', meta: { event_start_date: '2026-03-05', recurring_pattern: { type: 'none' } } };
        expect(getEventLink(event)).toBe('https://x.test/event/a/');
        expect(getEventLink({ link: 'https://x.test/event/b/', meta: {} })).toBe('https://x.test/event/b/');
    });
});
