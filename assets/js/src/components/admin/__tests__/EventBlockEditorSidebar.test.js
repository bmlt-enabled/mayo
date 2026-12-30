import { act } from 'react';
import { createRoot } from 'react-dom/client';
import EventBlockEditorSidebar from '../EventBlockEditorSidebar';

// The @wordpress packages mocked as virtual are provided by WordPress, not installed.
const mockStore = { meta: {} };

jest.mock('@wordpress/data', () => ({
    useSelect: (select) => select(() => ({
        getCurrentPostType: () => 'mayo_event',
        getCurrentPostId: () => 1,
        getEditedPostAttribute: (key) => (key === 'meta' ? mockStore.meta : 'auto-draft'),
    })),
    // Like the block editor, merge the meta keys given into the current meta.
    useDispatch: () => ({
        editPost: ({ meta }) => { mockStore.meta = { ...mockStore.meta, ...meta }; },
    }),
}), { virtual: true });

jest.mock('@wordpress/components', () => {
    const Box = ({ children }) => <div>{children}</div>;
    return {
        PanelBody: Box,
        Notice: Box,
        Button: ({ children, onClick }) => <button onClick={onClick}>{children}</button>,
        TextControl: () => null,
        SelectControl: () => null,
        CheckboxControl: () => null,
        RadioControl: () => null,
        Spinner: () => null,
        __experimentalNumberControl: () => null,
    };
}, { virtual: true });

jest.mock('@wordpress/editor', () => ({
    PluginDocumentSettingPanel: ({ children }) => <div>{children}</div>,
}), { virtual: true });

jest.mock('../../providers/EventProvider', () => ({
    useEventProvider: () => ({ serviceBodies: [] }),
}));

describe('EventBlockEditorSidebar', () => {
    let container;
    let root;

    beforeEach(() => {
        global.IS_REACT_ACT_ENVIRONMENT = true;
        container = document.createElement('div');
        document.body.appendChild(container);
        root = createRoot(container);
        // WordPress hands the editor every registered key, empty ones included.
        mockStore.meta = {
            location_name: 'New Hall',
            location_details: '',
            contact_name: '',
            timezone: 'America/New_York',
        };
        window.mayoLocations = { locations: [], ajaxUrl: '/wp-admin/admin-ajax.php', nonce: 'n' };
    });

    afterEach(async () => {
        await act(async () => root.unmount());
        container.remove();
        delete window.mayoLocations;
        delete window.fetch;
    });

    it('keeps fields edited while "Save as location" is running', async () => {
        let reply;
        window.fetch = jest.fn(() => new Promise((resolve) => { reply = resolve; }));
        await act(async () => root.render(<EventBlockEditorSidebar />));

        const button = [...container.querySelectorAll('button')].find((b) => b.textContent === 'Save as location');
        await act(async () => button.click());

        mockStore.meta = { ...mockStore.meta, location_details: 'Room 2', contact_name: 'Sam' };
        await act(async () => reply({
            json: () => Promise.resolve({
                success: true,
                data: { location: { id: 11, name: 'New Hall', address: '', details: '' }, existing: false },
            }),
        }));

        expect(mockStore.meta).toMatchObject({
            _mayo_location_id: 11,
            location_details: 'Room 2',
            contact_name: 'Sam',
        });
    });
});
