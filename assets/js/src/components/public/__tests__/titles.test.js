/**
 * Titles come from public submissions and other sites, so they are text and
 * must never be parsed as HTML.
 */
import fs from 'fs';
import path from 'path';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import EventCard from '../cards/EventCard';
import EventList from '../EventList';
import { apiFetch, escapeHtml } from '../../../util';

jest.mock('../../../util', () => ({
    ...jest.requireActual('../../../util'),
    apiFetch: jest.fn(),
}));
jest.mock('../../providers/EventProvider', () => ({
    useEventProvider: () => ({
        updateExternalServiceBodies: jest.fn(),
        getServiceBodyName: () => '',
    }),
}));

global.IS_REACT_ACT_ENVIRONMENT = true;

const HOSTILE = '<img src=x onerror=alert(1)>';
const event = {
    id: 1,
    title: { rendered: `Q&A ${HOSTILE}` },
    content: { rendered: '<p class="body">Bring <b>food</b></p>' },
    link: 'https://example.org/e',
    meta: {
        event_start_date: '2099-01-01',
        event_end_date: '2099-01-01',
        event_start_time: '10:00',
        event_type: HOSTILE,
        location_name: HOSTILE,
    },
    categories: [{ id: 1, name: HOSTILE }],
    tags: [{ id: 2, name: HOSTILE }],
};

let container;
let root;

beforeEach(() => {
    global.IntersectionObserver = class { observe() {} unobserve() {} disconnect() {} };
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
});

afterEach(() => {
    act(() => root.unmount());
    container.remove();
    jest.restoreAllMocks();
});

test('an event card shows the title as text', () => {
    act(() => root.render(<EventCard event={event} timeFormat="12hour" />));

    expect(container.querySelector('h3').textContent).toBe(`Q&A ${HOSTILE}`);
    expect(container.querySelector('img[onerror]')).toBeNull();
});

test('the print view escapes everything except the description', async () => {
    apiFetch.mockResolvedValue({ events: [event], pagination: { total_pages: 1, current_page: 1 }, sources: {} });
    // One object for every render: the list refetches when settings change.
    const settings = { infiniteScroll: false };
    const write = jest.fn();
    jest.spyOn(window, 'open').mockReturnValue({ document: { write, close: jest.fn() } });
    document.title = `Events ${HOSTILE}`;

    await act(async () => root.render(<EventList settings={settings} />));
    const button = container.querySelector('.mayo-print-button');
    expect(button).not.toBeNull();
    act(() => button.click());

    const page = new DOMParser().parseFromString(write.mock.calls[0][0], 'text/html');
    expect(page.querySelector('img')).toBeNull();
    expect(page.querySelector('.mayo-print-event-title').textContent).toBe(`Q&A ${HOSTILE}`);
    expect(page.querySelector('.mayo-print-event-tag').textContent).toBe(HOSTILE);
    expect(page.querySelector('.body b').textContent).toBe('food');
});

test('no public component inserts a title as HTML', () => {
    const dir = path.join(__dirname, '..');
    const files = fs.readdirSync(dir, { recursive: true }).filter(f => f.endsWith('.js') && !f.includes('__tests__'));
    expect(files.length).toBeGreaterThan(10);
    files.forEach(file => {
        const source = fs.readFileSync(path.join(dir, file), 'utf8');
        expect([file, source.match(/__html:\s*[\w.]*title[\w.]*/gi)]).toEqual([file, null]);
    });
});

test('escapeHtml covers attribute quotes and missing values', () => {
    expect(escapeHtml(`<a href="x" title='y'>&`)).toBe('&lt;a href=&quot;x&quot; title=&#39;y&#39;&gt;&amp;');
    expect(escapeHtml(undefined)).toBe('');
});
