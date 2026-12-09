/**
 * Multi-day events render as spanning bars with a full date range tooltip. [#345]
 */
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import CalendarView from '../CalendarView';

jest.mock('../../providers/EventProvider', () => ({
    useEventProvider: () => ({ getServiceBodyName: (id) => id }),
}));
jest.mock('../EventModal', () => () => null);

const makeEvent = (id, title, start, end, startTime, endTime) => ({
    id,
    title: { rendered: title },
    categories: [],
    tags: [],
    meta: {
        event_start_date: start,
        event_end_date: end,
        event_start_time: startTime,
        event_end_time: endTime,
    },
});

let container;
let root;

beforeAll(() => {
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
});

beforeEach(() => {
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
});

afterEach(() => {
    act(() => root.unmount());
    container.remove();
});

const render = (events) => {
    act(() => {
        root.render(
            <CalendarView
                events={events}
                timeFormat="12hour"
                currentDate={new Date(2026, 2, 1)}
                onMonthChange={() => {}}
                loading={false}
            />
        );
    });
};

test('a multi-day event is one bar per week, titled in every week', () => {
    // Saturday Mar 28 to Wednesday Apr 1: wraps a week and runs into April.
    render([makeEvent(1, 'Convention', '2026-03-28', '2026-04-01', '12:00', '13:00')]);

    const bars = container.querySelectorAll('.mayo-calendar-span');
    expect(bars).toHaveLength(2);
    bars.forEach(bar => {
        expect(bar.querySelector('.event-title').textContent).toBe('Convention');
    });

    // First bar: Saturday only, holds the start time. Second: Sun-Wed.
    expect(bars[0].style.gridColumn).toBe('7 / span 1');
    expect(bars[0].className).toContain('mayo-multi-day-start');
    expect(bars[0].querySelector('.event-time').textContent).toBe('12:00pm');
    expect(bars[1].style.gridColumn).toBe('1 / span 4');
    expect(bars[1].className).toContain('mayo-multi-day-end');
    expect(bars[1].querySelector('.event-time')).toBeNull();

    // No per-day copies of the event inside day cells.
    expect(container.querySelectorAll('.mayo-calendar-events .mayo-calendar-event')).toHaveLength(0);
});

test('the grid shows trailing days of the next month', () => {
    render([]);
    const outside = [...container.querySelectorAll('.mayo-calendar-day.outside-month .mayo-calendar-date')]
        .map(el => el.textContent);
    // March 2026 ends on Tuesday the 31st: Apr 1-4 fill the last week.
    expect(outside).toEqual(['1', '2', '3', '4']);
    expect(container.querySelectorAll('.mayo-calendar-week')).toHaveLength(5);
});

test('hovering any day of a multi-day bar shows the full start and end', () => {
    render([makeEvent(1, 'Convention', '2026-03-28', '2026-04-01', '12:00', '13:00')]);

    const continuation = container.querySelectorAll('.mayo-calendar-span')[1];
    act(() => {
        continuation.dispatchEvent(new MouseEvent('mouseover', { bubbles: true }));
    });

    const tooltip = document.querySelector('.mayo-calendar-tooltip');
    expect(tooltip).not.toBeNull();
    expect(tooltip.textContent).toContain('Sat, Mar 28, 12:00pm – Wed, Apr 1, 1:00pm');
    expect(tooltip.textContent).not.toContain('12:00pm - 1:00pm');
});

test('single-day events still show their time range in the tooltip', () => {
    render([makeEvent(2, 'Meeting', '2026-03-10', '2026-03-10', '19:00', '20:00')]);

    const pill = container.querySelector('.mayo-calendar-events .mayo-calendar-event');
    expect(pill).not.toBeNull();
    act(() => {
        pill.dispatchEvent(new MouseEvent('mouseover', { bubbles: true }));
    });
    expect(document.querySelector('.mayo-calendar-tooltip').textContent).toContain('7:00pm - 8:00pm');
});
