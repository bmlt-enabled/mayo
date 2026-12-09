/**
 * Pure layout helpers for the month calendar (CalendarView). [#345]
 *
 * The calendar is laid out week by week. Each week row places multi-day
 * events as bars that span the days they cover (one "lane" per row of bars),
 * and single-day events inside each day cell beneath the bars.
 */
import { parseLocalDate } from '../../util';

const MS_PER_DAY = 24 * 60 * 60 * 1000;

const addDays = (date, days) =>
    new Date(date.getFullYear(), date.getMonth(), date.getDate() + days);

// Whole days from a to b. Rounded so DST transitions don't skew the count.
const dayDiff = (a, b) => Math.round((b - a) / MS_PER_DAY);

const compareStartTime = (a, b) =>
    (a.meta.event_start_time || '00:00').localeCompare(b.meta.event_start_time || '00:00');

export const toDateKey = (date) =>
    `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;

/**
 * The weeks shown for a month: from the Sunday on or before the 1st through
 * the Saturday on or after the last day, so leading and trailing days of the
 * adjacent months fill out the grid.
 *
 * @return {Date[][]} One array of 7 local-midnight dates per week.
 */
export const getCalendarWeeks = (year, month) => {
    const firstOfMonth = new Date(year, month, 1);
    const lastOfMonth = new Date(year, month + 1, 0);
    const gridStart = addDays(firstOfMonth, -firstOfMonth.getDay());
    const gridEnd = addDays(lastOfMonth, 6 - lastOfMonth.getDay());

    const weeks = [];
    for (let weekStart = gridStart; weekStart <= gridEnd; weekStart = addDays(weekStart, 7)) {
        weeks.push(Array.from({ length: 7 }, (_, i) => addDays(weekStart, i)));
    }
    return weeks;
};

/**
 * First and last visible dates of a month's grid, as YYYY-MM-DD strings,
 * for fetching every event the grid can show.
 */
export const getCalendarRange = (year, month) => {
    const weeks = getCalendarWeeks(year, month);
    return {
        startDate: toDateKey(weeks[0][0]),
        endDate: toDateKey(weeks[weeks.length - 1][6]),
    };
};

/**
 * An event's date span. A missing or earlier-than-start end date is treated
 * as a single-day event.
 *
 * @return {{start: Date, end: Date, isMultiDay: boolean}|null}
 */
export const getEventDateSpan = (event) => {
    const start = parseLocalDate(event?.meta?.event_start_date || '');
    if (!start) return null;

    let end = parseLocalDate(event.meta.event_end_date || '');
    if (!end || end < start) end = start;

    return { start, end, isMultiDay: end > start };
};

/**
 * Lay out one week of the calendar.
 *
 * @param {Date[]} weekDays The week's 7 dates (Sunday first).
 * @param {Object[]} events Events to place.
 * @return {{
 *   segments: {event: Object, startCol: number, span: number, lane: number, isStart: boolean, isEnd: boolean}[],
 *   laneCount: number,
 *   singleDayEvents: Object[][]
 * }} Multi-day bars clipped to the week (startCol 0-6, isStart/isEnd true when
 *    the event begins/ends inside this week), the number of bar lanes, and
 *    the single-day events of each day sorted by start time.
 */
export const layoutWeek = (weekDays, events) => {
    const weekStart = weekDays[0];
    const weekEnd = weekDays[6];
    const multiDay = [];
    const singleDayEvents = Array.from({ length: 7 }, () => []);

    events.forEach(event => {
        const span = getEventDateSpan(event);
        if (!span || span.end < weekStart || span.start > weekEnd) return;

        if (span.isMultiDay) {
            multiDay.push({ event, ...span });
        } else {
            singleDayEvents[dayDiff(weekStart, span.start)].push(event);
        }
    });

    // Earlier starts first, then longer events, so bars stack predictably.
    multiDay.sort((a, b) =>
        (a.start - b.start) || (b.end - a.end) || compareStartTime(a.event, b.event)
    );

    // laneEnds[i] is the last column occupied in lane i.
    const laneEnds = [];
    const segments = multiDay.map(({ event, start, end }) => {
        const startCol = start < weekStart ? 0 : dayDiff(weekStart, start);
        const endCol = end > weekEnd ? 6 : dayDiff(weekStart, end);

        let lane = laneEnds.findIndex(lastCol => lastCol < startCol);
        if (lane === -1) {
            lane = laneEnds.length;
            laneEnds.push(endCol);
        } else {
            laneEnds[lane] = endCol;
        }

        return {
            event,
            startCol,
            span: endCol - startCol + 1,
            lane,
            isStart: start >= weekStart,
            isEnd: end <= weekEnd,
        };
    });

    singleDayEvents.forEach(dayEvents => dayEvents.sort(compareStartTime));

    return { segments, laneCount: laneEnds.length, singleDayEvents };
};

/**
 * "Fri, Mar 13, 12:00pm – Sun, Mar 15, 1:00pm" for a multi-day event, so the
 * tooltip on any day of the bar shows when the whole event starts and ends.
 *
 * @param {Object} event
 * @param {Function} formatTime Formats an HH:MM time for display.
 * @param {string[]} weekdayLabels Short weekday names, Sunday first.
 * @param {string[]} monthLabels Short month names, January first.
 */
export const formatMultiDayRange = (event, formatTime, weekdayLabels, monthLabels) => {
    const span = getEventDateSpan(event);
    if (!span) return '';

    const part = (date, time) => {
        const label = `${weekdayLabels[date.getDay()]}, ${monthLabels[date.getMonth()]} ${date.getDate()}`;
        return time ? `${label}, ${formatTime(time)}` : label;
    };

    return `${part(span.start, event.meta.event_start_time)} – ${part(span.end, event.meta.event_end_time)}`;
};
