/**
 * /subscribe needs the same single-use form token as the other public forms.
 */
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import SubscribeForm from '../SubscribeForm';
import { apiFetch } from '../../../util';

jest.mock('../../../util', () => ({
    ...jest.requireActual('../../../util'),
    apiFetch: jest.fn(),
}));
jest.mock('../../providers/EventProvider', () => ({
    useEventProvider: () => ({ getServiceBodyName: () => '' }),
}));

global.IS_REACT_ACT_ENVIRONMENT = true;

test('sends the form token and gets a new one once it is used', async () => {
    let issued = 0;
    let attempts = 0;
    apiFetch.mockImplementation((endpoint) => {
        if (endpoint === '/form-token') {
            issued += 1;
            return Promise.resolve({ token: `token-${issued}` });
        }
        if (endpoint === '/subscribe' && ++attempts === 1) {
            return Promise.reject(Object.assign(new Error('Too quickly'), { code: 'mayo_form_too_fast' }));
        }
        if (endpoint === '/subscribe') return Promise.resolve({ success: true, message: 'Check your inbox' });
        return Promise.resolve({ categories: [], tags: [], service_bodies: [] });
    });
    const container = document.createElement('div');
    document.body.appendChild(container);
    const root = createRoot(container);
    await act(async () => root.render(<SubscribeForm />));

    expect(container.querySelector('input[name="mayo_website"]')).not.toBeNull();

    const email = container.querySelector('input[type="email"]');
    act(() => {
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(email, 'a@example.org');
        email.dispatchEvent(new Event('input', { bubbles: true }));
    });
    const submit = () => act(async () => {
        container.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    });
    await submit();
    expect(container.textContent).toContain('Too quickly');
    await submit();
    expect(container.textContent).toContain('Check your inbox');
    await submit();

    const bodies = apiFetch.mock.calls.filter(([e]) => e === '/subscribe').map(([, o]) => JSON.parse(o.body));
    expect(bodies[0]).toEqual({ email: 'a@example.org', mayo_form_token: 'token-1', mayo_website: '' });
    expect(bodies[1].mayo_form_token).toBe('token-1');
    expect(bodies[2].mayo_form_token).toBe('token-2');

    act(() => root.unmount());
});
