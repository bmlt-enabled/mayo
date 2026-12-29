import { act } from 'react';
import { createRoot } from 'react-dom/client';
import LocationPicker from '../LocationPicker';

jest.mock('@wordpress/components', () => ({
    SelectControl: ({ value, options, onChange }) => (
        <select value={value} onChange={(e) => onChange(e.target.value)}>
            {options.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
        </select>
    ),
    Button: ({ children, onClick }) => <button onClick={onClick}>{children}</button>,
    Notice: ({ children }) => <div>{children}</div>,
}), { virtual: true }); // Provided by WordPress, not installed.

describe('LocationPicker', () => {
    const church = { id: 10, name: "St. Mary's Church", address: '245 Maple Street', details: 'Side door' };

    let container;
    let root;

    beforeAll(() => {
        global.IS_REACT_ACT_ENVIRONMENT = true;
    });

    const mount = (element) => act(async () => root.render(element));

    beforeEach(() => {
        container = document.createElement('div');
        document.body.appendChild(container);
        root = createRoot(container);
        window.mayoLocations = { locations: [church], ajaxUrl: '/wp-admin/admin-ajax.php', nonce: 'n' };
    });

    afterEach(async () => {
        await act(async () => root.unmount());
        container.remove();
        delete window.mayoLocations;
        delete window.fetch;
    });

    it('renders nothing without editor data', async () => {
        delete window.mayoLocations;
        await mount(<LocationPicker postId={1} meta={{}} onChange={() => {}} />);
        expect(container.innerHTML).toBe('');
    });

    it('fills the location fields through the editor when one is chosen', async () => {
        const onChange = jest.fn();
        await mount(<LocationPicker postId={1} meta={{}} onChange={onChange} />);

        const select = container.querySelector('select');
        await act(async () => {
            select.value = '10';
            select.dispatchEvent(new Event('change', { bubbles: true }));
        });

        expect(onChange).toHaveBeenCalledWith({
            _mayo_location_id: 10,
            location_name: "St. Mary's Church",
            location_address: '245 Maple Street',
            location_details: 'Side door',
        });
    });

    it('saves the typed venue and links it without overwriting the fields', async () => {
        const onChange = jest.fn();
        window.fetch = jest.fn().mockResolvedValue({
            json: () => Promise.resolve({
                success: true,
                data: { location: { id: 11, name: 'New Hall', address: '9 Oak Ave', details: '' }, existing: false },
            }),
        });
        await mount(
            <LocationPicker postId={1} meta={{ location_name: 'New Hall', location_address: '9 Oak Ave' }} onChange={onChange} />
        );

        const button = [...container.querySelectorAll('button')].find((b) => b.textContent === 'Save as location');
        await act(async () => button.click());

        expect(onChange).toHaveBeenCalledWith({ _mayo_location_id: 11 });
        const body = window.fetch.mock.calls[0][1].body;
        expect(body.get('name')).toBe('New Hall');
        expect(body.get('event')).toBe('1');
    });

    it('treats a link to a missing location as no link', async () => {
        const onChange = jest.fn();
        const meta = { _mayo_location_id: 99, location_address: '245 Maple Street' };
        await mount(<LocationPicker postId={1} meta={meta} onChange={onChange} />);

        expect(container.querySelector('select').value).toBe('0');
        const labels = [...container.querySelectorAll('button')].map((b) => b.textContent);
        expect(labels).toEqual(['Use this', 'Save as location']);
    });
});
