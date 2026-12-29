import { SelectControl, Button, Notice } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { findSuggestions } from '../../locationMatch';

/**
 * Saved location picker for the event sidebar (#350).
 *
 * Changes go through the editor's own meta store, so the location fields below stay in step and
 * are saved with the event. `window.mayoLocations` is only printed for users who can edit posts.
 *
 * @param {Object}   props
 * @param {number}   props.postId   Event ID.
 * @param {Object}   props.meta     Edited post meta.
 * @param {Function} props.onChange Receives the meta keys to change.
 */
const LocationPicker = ({ postId, meta, onChange }) => {
    const data = window.mayoLocations;
    const [locations, setLocations] = useState(data?.locations || []);
    const [isSaving, setIsSaving] = useState(false);
    const [message, setMessage] = useState(null);

    if (!data) return null;

    // A link to a location that is not in the list (in the Trash, say) counts as no link.
    const linked = Number(meta._mayo_location_id) || 0;
    const selected = locations.some((item) => item.id === linked) ? linked : 0;
    const name = meta.location_name || '';
    const address = meta.location_address || '';
    const hasVenue = name.trim() !== '' || address.trim() !== '';
    const suggestions = !selected && hasVenue ? findSuggestions(locations, name, address) : [];

    const pick = (id) => {
        setMessage(null);
        const location = locations.find((item) => item.id === id);
        if (!location) {
            onChange({ _mayo_location_id: 0 });
            return;
        }
        onChange({
            _mayo_location_id: location.id,
            location_name: location.name,
            location_address: location.address,
            location_details: location.details,
        });
    };

    const saveAsLocation = async () => {
        setIsSaving(true);
        setMessage(null);
        try {
            const response = await window.fetch(data.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                body: new URLSearchParams({
                    action: 'mayo_save_location',
                    _ajax_nonce: data.nonce,
                    event: postId,
                    name,
                    address,
                    details: meta.location_details || '',
                }),
            });
            const result = await response.json();
            if (!result.success) {
                throw new Error(result.data?.message);
            }
            const { location, existing } = result.data;
            setLocations((current) =>
                current.some((item) => item.id === location.id) ? current : [...current, location]
            );
            // Link only: keep what was typed for this event.
            onChange({ _mayo_location_id: location.id });
            setMessage({
                status: 'success',
                text: existing
                    ? __('Linked to an existing saved location. Save the event to keep the link.', 'mayo-events-manager')
                    : __('Saved to Locations. Save the event to keep the link.', 'mayo-events-manager'),
            });
        } catch (error) {
            setMessage({
                status: 'error',
                text: error.message || __('Could not save the location.', 'mayo-events-manager'),
            });
        }
        setIsSaving(false);
    };

    return (
        <div className="mayo-location-picker" style={{ marginBottom: '16px' }}>
            <SelectControl
                label={__('Saved location', 'mayo-events-manager')}
                help={__('Choosing one fills in the fields below.', 'mayo-events-manager')}
                value={String(selected)}
                options={[
                    { label: __('— None (use the fields below) —', 'mayo-events-manager'), value: '0' },
                    ...locations.map((location) => ({ label: location.name, value: String(location.id) })),
                ]}
                onChange={(value) => pick(Number(value))}
                __nextHasNoMarginBottom={true}
                __next40pxDefaultSize={true}
            />

            {suggestions.length > 0 && (
                <Notice status="warning" isDismissible={false}>
                    <strong>{__('Possible match:', 'mayo-events-manager')}</strong>
                    {suggestions.map((location) => (
                        <div key={location.id}>
                            {location.name}{' '}
                            <Button variant="link" onClick={() => pick(location.id)}>
                                {__('Use this', 'mayo-events-manager')}
                            </Button>
                        </div>
                    ))}
                </Notice>
            )}

            {!selected && hasVenue && (
                <Button variant="secondary" isBusy={isSaving} disabled={isSaving} onClick={saveAsLocation}>
                    {__('Save as location', 'mayo-events-manager')}
                </Button>
            )}

            {message && (
                <Notice status={message.status} isDismissible={false}>{message.text}</Notice>
            )}
        </div>
    );
};

export default LocationPicker;
