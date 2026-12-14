/**
 * The public forms fetch a single-use anti-bot token and carry a honeypot. [#364]
 */
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { useSubmissionGuard, TOKEN_FIELD, HONEYPOT_FIELD } from '../useSubmissionGuard';

global.IS_REACT_ACT_ENVIRONMENT = true;

let container;
let root;
let guard;

const Harness = () => {
    guard = useSubmissionGuard();
    return <form>{guard.honeypotField}</form>;
};

const flush = () => act(async () => {
    await Promise.resolve();
    await Promise.resolve();
});

beforeEach(() => {
    let n = 0;
    global.fetch = jest.fn(() => {
        n += 1;
        return Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ token: `token-${n}` }),
        });
    });
    window.mayoApiSettings = { root: 'https://example.com/wp-json/', nonce: 'stale-nonce' };
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
});

afterEach(() => {
    act(() => root.unmount());
    container.remove();
    delete window.mayoApiSettings;
});

const mount = async () => {
    act(() => root.render(<Harness />));
    await flush();
};

it('fetches an uncached form token on load without sending the nonce', async () => {
    await mount();

    expect(global.fetch).toHaveBeenCalledTimes(1);
    const [url, options] = global.fetch.mock.calls[0];
    expect(url).toBe('https://example.com/wp-json/event-manager/v1/form-token');
    expect(options.cache).toBe('no-store');
    expect(options.headers['X-WP-Nonce']).toBeUndefined();
    expect(guard.token).toBe('token-1');
});

it('appends the token and an empty honeypot to the submission', async () => {
    await mount();

    const data = guard.appendTo(new FormData());
    expect(data.get(TOKEN_FIELD)).toBe('token-1');
    expect(data.get(HONEYPOT_FIELD)).toBe('');
});

it('renders the honeypot off-screen and out of the tab order', async () => {
    await mount();

    const input = container.querySelector(`input[name="${HONEYPOT_FIELD}"]`);
    expect(input).not.toBeNull();
    expect(input.tabIndex).toBe(-1);
    expect(input.getAttribute('autocomplete')).toBe('off');
    expect(input.closest('[aria-hidden="true"]')).not.toBeNull();
});

it('gets a new token on refresh, since each one is single-use', async () => {
    await mount();

    await act(async () => {
        await guard.refresh();
    });

    expect(global.fetch).toHaveBeenCalledTimes(2);
    expect(guard.appendTo(new FormData()).get(TOKEN_FIELD)).toBe('token-2');
});
