/**
 * Month calendar layout: multi-day events span days as bars. [#345]
 */
import {
    getCalendarWeeks,
    getCalendarRange,
    getEventDateSpan,
    layoutWeek,
    formatMultiDayRange,
    toDateKey,
} from '../calendarLayout';

const event = (id, start, end = '', startTime = '', endTime = '') => ({
    id,
    meta: {
        event_start_date: start,
        event_end_date: end,
        event_start_time: startTime,
        event_end_time: endTime,
    },
});

// The week of 2026-03-08 (Sun) to 2026-03-14 (Sat).
const marchWeek = getCalendarWeeks(2026, 2)[1];

describe('getCalendarWeeks', () => {
    test('fills the grid with days from the adjacent months', () => {
        // March 2026 starts on a Sunday and ends on a Tuesday.
        const weeks = getCalendarWeeks(2026, 2);
        expect(weeks).toHaveLength(5);
        expect(toDateKey(weeks[0][0])).toBe('2026-03-01');
        expect(toDateKey(weeks[4][6])).toBe('2026-04-04');
        weeks.forEach(week => expect(week).toHaveLength(7));
    });

    test('starts on the Sunday before the 1st', () => {
        // May 2026 starts on a Friday.
        const weeks = getCalendarWeeks(2026, 4);
        expect(toDateKey(weeks[0][0])).toBe('2026-04-26');
        expect(toDateKey(weeks[0][5])).toBe('2026-05-01');
    });

    test('every day is a consecutive local date across DST changes', () => {
        // US DST starts 2026-03-08 and ends 2026-11-01.
        [2, 10].forEach(month => {
            const days = getCalendarWeeks(2026, month).flat();
            for (let i = 1; i < days.length; i++) {
                const prev = days[i - 1];
                const expected = new Date(prev.getFullYear(), prev.getMonth(), prev.getDate() + 1);
                expect(toDateKey(days[i])).toBe(toDateKey(expected));
            }
        });
    });
});

describe('getCalendarRange', () => {
    test('covers the visible grid, not just the month', () => {
        expect(getCalendarRange(2026, 4)).toEqual({ startDate: '2026-04-26', endDate: '2026-06-06' });
    });
});

describe('getEventDateSpan', () => {
    test('treats a missing or earlier end date as single-day', () => {
        expect(getEventDateSpan(event(1, '2026-03-10')).isMultiDay).toBe(false);
        expect(getEventDateSpan(event(1, '2026-03-10', '2026-03-09')).isMultiDay).toBe(false);
        expect(getEventDateSpan(event(1, '2026-03-10', '2026-03-10')).isMultiDay).toBe(false);
        expect(getEventDateSpan(event(1, '2026-03-10', '2026-03-12')).isMultiDay).toBe(true);
    });

    test('returns null without a valid start date', () => {
        expect(getEventDateSpan(event(1, ''))).toBeNull();
        expect(getEventDateSpan(event(1, 'not-a-date'))).toBeNull();
    });
});

describe('layoutWeek', () => {
    test('a multi-day event is one bar spanning its days, not one entry per day', () => {
        // Friday noon to Sunday 1pm, like a convention. Fri-Sat in this week.
        const convention = event(1, '2026-03-13', '2026-03-15', '12:00', '13:00');
        const { segments, laneCount, singleDayEvents } = layoutWeek(marchWeek, [convention]);

        expect(laneCount).toBe(1);
        expect(segments).toHaveLength(1);
        expect(segments[0]).toMatchObject({ startCol: 5, span: 2, lane: 0, isStart: true, isEnd: false });
        singleDayEvents.forEach(day => expect(day).toHaveLength(0));
    });

    test('an event wrapping weeks continues in the next week with isStart false', () => {
        const convention = event(1, '2026-03-13', '2026-03-15');
        const nextWeek = getCalendarWeeks(2026, 2)[2];
        const { segments } = layoutWeek(nextWeek, [convention]);

        expect(segments).toHaveLength(1);
        expect(segments[0]).toMatchObject({ startCol: 0, span: 1, isStart: false, isEnd: true });
    });

    test('an event covering the whole week is a middle segment', () => {
        const long = event(1, '2026-03-01', '2026-03-31');
        const { segments } = layoutWeek(marchWeek, [long]);
        expect(segments[0]).toMatchObject({ startCol: 0, span: 7, isStart: false, isEnd: false });
    });

    test('an event continuing into next month spans the trailing days', () => {
        // March 30 - April 2, 2026: last grid week of March shows both months.
        const weeks = getCalendarWeeks(2026, 2);
        const lastWeek = weeks[weeks.length - 1];
        const { segments } = layoutWeek(lastWeek, [event(1, '2026-03-30', '2026-04-02')]);
        expect(segments[0]).toMatchObject({ startCol: 1, span: 4, isStart: true, isEnd: true });
    });

    test('overlapping bars get separate lanes; non-overlapping bars share one', () => {
        const a = event(1, '2026-03-08', '2026-03-10');
        const b = event(2, '2026-03-09', '2026-03-12');
        const c = event(3, '2026-03-11', '2026-03-14');
        const { segments, laneCount } = layoutWeek(marchWeek, [c, b, a]);

        const laneOf = id => segments.find(s => s.event.id === id).lane;
        expect(laneCount).toBe(2);
        expect(laneOf(1)).toBe(0);
        expect(laneOf(2)).toBe(1);
        expect(laneOf(3)).toBe(0); // a ended on Tuesday, so c reuses its lane
    });

    test('longer events stack above shorter ones starting the same day', () => {
        const short = event(1, '2026-03-09', '2026-03-10');
        const long = event(2, '2026-03-09', '2026-03-13');
        const { segments } = layoutWeek(marchWeek, [short, long]);
        expect(segments.map(s => s.event.id)).toEqual([2, 1]);
    });

    test('single-day events go to their day, sorted by start time', () => {
        const late = event(1, '2026-03-10', '', '19:00');
        const early = event(2, '2026-03-10', '', '08:00');
        const other = event(3, '2026-03-14', '2026-03-14');
        const { segments, singleDayEvents } = layoutWeek(marchWeek, [late, early, other]);

        expect(segments).toHaveLength(0);
        expect(singleDayEvents[2].map(e => e.id)).toEqual([2, 1]);
        expect(singleDayEvents[6].map(e => e.id)).toEqual([3]);
    });

    test('ignores events outside the week and events without a start date', () => {
        const before = event(1, '2026-03-01', '2026-03-07');
        const after = event(2, '2026-03-15');
        const noDate = event(3, '');
        const { segments, singleDayEvents } = layoutWeek(marchWeek, [before, after, noDate]);
        expect(segments).toHaveLength(0);
        expect(singleDayEvents.flat()).toHaveLength(0);
    });
});

describe('formatMultiDayRange', () => {
    const weekdays = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const fmt = t => `<${t}>`;

    test('shows start and end day with times', () => {
        const convention = event(1, '2026-03-13', '2026-03-15', '12:00', '13:00');
        expect(formatMultiDayRange(convention, fmt, weekdays, months))
            .toBe('Fri, Mar 13, <12:00> – Sun, Mar 15, <13:00>');
    });

    test('omits missing times', () => {
        const allDay = event(1, '2026-03-30', '2026-04-02');
        expect(formatMultiDayRange(allDay, fmt, weekdays, months))
            .toBe('Mon, Mar 30 – Thu, Apr 2');
    });
});
