import { useState, useEffect, useMemo } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { useEventProvider } from '../providers/EventProvider';
import { apiFetch, getInitialMonthlyDate, getInitialWeekdayPattern } from '../../util';
import TimeField from './TimeField';
import { getTimezonesByRegion, getUserTimezone } from '../../timezones';
import { useSubmissionGuard } from './useSubmissionGuard';

const EventForm = () => {
    // Get the settings from the data attribute
    const formElement = document.getElementById('mayo-event-form');
    const settingsKey = formElement?.dataset?.settings;
    const settings = window[settingsKey] || {};
    
    // Get categories from shortcode parameter
    const categoriesParam = formElement?.dataset?.categories || '';
    const categoriesFilter = useMemo(() => (
        categoriesParam
            ? categoriesParam.split(',').map(slug => slug.trim().toLowerCase())
            : []
    ), [categoriesParam]);
    // Split categories into included and excluded
    const includedCategories = useMemo(() => categoriesFilter.filter(slug => !slug.startsWith('-')), [categoriesFilter]);
    const excludedCategories = useMemo(() => categoriesFilter.filter(slug => slug.startsWith('-')).map(slug => slug.substring(1)), [categoriesFilter]);
    
    // Get tags from shortcode parameter
    const tagsParam = formElement?.dataset?.tags || '';
    const tagsFilter = useMemo(() => (
        tagsParam
            ? tagsParam.split(',').map(slug => slug.trim().toLowerCase())
            : []
    ), [tagsParam]);
    // Split tags into included and excluded
    const includedTags = useMemo(() => tagsFilter.filter(slug => !slug.startsWith('-')), [tagsFilter]);
    const excludedTags = useMemo(() => tagsFilter.filter(slug => slug.startsWith('-')).map(slug => slug.substring(1)), [tagsFilter]);

    // "none" hides the entire taxonomy section (header and fields)
    const showCategories = categoriesParam.trim().toLowerCase() !== 'none';
    const showTags = tagsParam.trim().toLowerCase() !== 'none';
    
    // Helper function to decode HTML entities
    const decodeHtmlEntities = (text) => {
        const textarea = document.createElement('textarea');
        textarea.innerHTML = text;
        return textarea.value;
    };

    // Today's date as YYYY-MM-DD in the browser's local time (for date input defaults)
    const getTodayLocalDate = () => {
        const d = new Date();
        const year = d.getFullYear();
        const month = String(d.getMonth() + 1).padStart(2, '0');
        const day = String(d.getDate()).padStart(2, '0');
        return `${year}-${month}-${day}`;
    };
    
    // Define default required fields that cannot be overridden
    const defaultRequiredFields = [
        'event_name',
        'event_type',
        'service_body',
        'email',
        'event_start_date',
        'event_start_time',
        'event_end_time',
        'event_end_date',
        'timezone'
    ];

    // Get additional required fields from settings
    const additionalRequiredFields = settings.additionalRequiredFields ? 
        settings.additionalRequiredFields.split(',').map(field => field.trim()) : 
        [];

    // Combine both arrays for all required fields
    const allRequiredFields = [...defaultRequiredFields, ...additionalRequiredFields];

    // Whether the private phone contact field should be shown (via shortcode param)
    const showPhone = settings.showPhone === 'true';

    // Time entry format for the Start/End fields: follows the WordPress "Time
    // Format" setting by default (resolved server-side), overridable per shortcode.
    const timeFormat = settings.timeFormat === '24hour' ? '24hour' : '12hour';

    // Filter service bodies based on configuration
    const getFilteredServiceBodies = () => {
        if (!serviceBodySettings.default_service_bodies) {
            return serviceBodies;
        }
        
        const allowedIds = serviceBodySettings.default_service_bodies
            .split(',')
            .map(id => id.trim())
            .filter(id => id);
        
        return serviceBodies.filter(body => allowedIds.includes(body.id.toString()));
    };

    // Check if we should show the service body field at all
    const shouldShowServiceBodyField = () => {
        // If no service body restriction, always show
        if (!serviceBodySettings.default_service_bodies) return true;
        
        // If only one service body is configured, hide the field (it will be auto-selected)
        const allowedIds = serviceBodySettings.default_service_bodies?.split(',').map(id => id.trim()).filter(id => id);
        return allowedIds.length > 1;
    };

    // Check if unaffiliated option should be shown
    const shouldShowUnaffiliated = () => {
        if (!serviceBodySettings.default_service_bodies) return true;
        return serviceBodySettings.default_service_bodies.includes('0');
    };

    const [formData, setFormData] = useState({
        event_name: '',
        event_type: '',
        event_start_date: getTodayLocalDate(),
        event_end_date: getTodayLocalDate(),
        event_start_time: '',
        event_end_time: '',
        timezone: getUserTimezone(),
        description: '',
        flyer: null,
        location_name: '',
        location_address: '',
        location_details: '',
        categories: [],
        tags: [],
        service_body: '',
        email: '',
        contact_name: '',
        phone: '',
        // Add recurring pattern fields
        recurring_pattern: {
            type: 'none',
            interval: 1,
            weekdays: [],
            endDate: '',
            monthlyType: 'date',
            monthlyDate: '',
            monthlyWeekday: ''
        }
    });
    const [isSubmitting, setIsSubmitting] = useState(false);
    const submissionGuard = useSubmissionGuard();
    const [message, setMessage] = useState(null);
    const [categories, setCategories] = useState([]);
    const [tags, setTags] = useState([]);
    const [error, setError] = useState(null);
    const { serviceBodies } = useEventProvider();
    const [uploadType, setUploadType] = useState(null);
    // Add state for recurring pattern UI
    const [showRecurringOptions, setShowRecurringOptions] = useState(false);
    // Add state for service body settings
    const [serviceBodySettings, setServiceBodySettings] = useState({
        default_service_bodies: ''
    });

    // Load service body settings
    useEffect(() => {
        const fetchSettings = async () => {
            try {
                const response = await apiFetch('/settings');
                
                // Start with global settings
                let finalSettings = {
                    default_service_bodies: response.default_service_bodies || ''
                };
                
                // Override with shortcode parameters if provided
                if (settings.defaultServiceBodies !== undefined && settings.defaultServiceBodies !== '') {
                    finalSettings.default_service_bodies = settings.defaultServiceBodies;
                }
                
                setServiceBodySettings(finalSettings);

                // If there are default service bodies and only one, pre-select it
                const defaultIds = finalSettings.default_service_bodies?.split(',').map(id => id.trim()).filter(id => id);
                if (defaultIds && defaultIds.length === 1) {
                    setFormData(prev => ({
                        ...prev,
                        service_body: defaultIds[0]
                    }));
                }
            } catch (error) {
                console.error('Error fetching service body settings:', error);
            }
        };
        
        fetchSettings();
    }, [settings]);

    useEffect(() => {
        const fetchTaxonomies = async () => {
            if (!showCategories && !showTags) {
                setCategories([]);
                setTags([]);
                return;
            }

            try {
                const [categoriesRes, tagsRes] = await Promise.all([
                    showCategories
                        ? fetch('/wp-json/wp/v2/categories?hide_empty=false&per_page=100')
                        : Promise.resolve(null),
                    showTags
                        ? fetch('/wp-json/wp/v2/tags?hide_empty=false&per_page=100')
                        : Promise.resolve(null)
                ]);

                if ((showCategories && !categoriesRes.ok) || (showTags && !tagsRes.ok)) {
                    throw new Error('Failed to fetch taxonomies');
                }

                if (showCategories) {
                    const categoriesData = await categoriesRes.json();

                    // Filter categories based on included and excluded categories
                    const filteredCategories = categoriesData.filter(cat => {
                        const catSlug = (cat.slug || '').toLowerCase();
                        if (includedCategories.length > 0) {
                            // If there are included categories, only show those
                            return includedCategories.includes(catSlug);
                        } else if (excludedCategories.length > 0) {
                            // If there are excluded categories, show all except those
                            return !excludedCategories.includes(catSlug);
                        }
                        // If no restrictions, show all categories
                        return true;
                    });

                    setCategories(Array.isArray(filteredCategories) ? filteredCategories : []);
                } else {
                    setCategories([]);
                }

                if (showTags) {
                    const tagsData = await tagsRes.json();

                    // Filter tags based on included and excluded tags
                    const filteredTags = tagsData.filter(tag => {
                        const tagSlug = (tag.slug || '').toLowerCase();
                        if (includedTags.length > 0) {
                            // If there are included tags, only show those
                            return includedTags.includes(tagSlug);
                        } else if (excludedTags.length > 0) {
                            // If there are excluded tags, show all except those
                            return !excludedTags.includes(tagSlug);
                        }
                        // If no restrictions, show all tags
                        return true;
                    });

                    setTags(Array.isArray(filteredTags) ? filteredTags : []);
                } else {
                    setTags([]);
                }
            } catch (error) {
                console.error('Error fetching taxonomies:', error);
                // Set empty arrays as fallback
                setCategories([]);
                setTags([]);
            }
        };
        
        fetchTaxonomies();
    }, [includedCategories, excludedCategories, includedTags, excludedTags, showCategories, showTags]);

    const handleSubmit = async (e) => {
        e.preventDefault();
        let requestSent = false;
        setIsSubmitting(true);
        setMessage(null);

        try {
            // Validate file type before submission
            if (formData.flyer) {
                const allowedTypes = ['image/jpeg', 'image/png', 'image/gif'];
                const fileExtension = formData.flyer.name.split('.').pop().toLowerCase();
                const allowedExtensions = ['jpg', 'jpeg', 'png', 'gif'];
                
                if (!allowedTypes.includes(formData.flyer.type) || !allowedExtensions.includes(fileExtension)) {
                    throw new Error(__('You did not attach a valid image file, so one will not be submitted.  Please choose a valid image file (JPG, PNG, or GIF)', 'mayo-events-manager'));
                }
            }

            // Check all required fields
            const missingFields = allRequiredFields.filter(field => {
                if (field === 'flyer') {
                    return !formData.flyer;
                }
                return !formData[field];
            });

            if (missingFields.length > 0) {
                throw new Error(sprintf(
                    /* translators: %s: comma-separated list of missing fields */
                    __('Please fill in all required fields: %s', 'mayo-events-manager'),
                    missingFields.join(', ')
                ));
            }

            const data = new FormData();
            
            // Add all form fields to FormData
            Object.keys(formData).forEach(key => {
                if (key === 'flyer' && formData[key] instanceof File) {
                    data.append('flyer', formData[key]);
                }
                // Convert arrays to comma-separated strings for categories and tags
                else if (key === 'categories' || key === 'tags') {
                    data.append(key, formData[key].join(','));
                }
                // Handle recurring pattern as JSON
                else if (key === 'recurring_pattern') {
                    data.append(key, JSON.stringify(formData[key]));
                }
                // Handle other fields
                else if (formData[key] != null && formData[key] !== '') {
                    data.append(key, formData[key]);
                }
            });

            // Anti-bot token and honeypot (#364)
            submissionGuard.appendTo(data);

            const nonce = window.mayoApiSettings?.nonce || 
                         document.querySelector('#_wpnonce')?.value || 
                         window.wpApiSettings?.nonce;

            requestSent = true;
            const result = await apiFetch('/submit-event', {
                method: 'POST',
                body: data,
                credentials: 'same-origin',
                headers: {
                    'X-WP-Nonce': nonce
                }
            });

            if (result.id || result.success) {
                setMessage({
                    type: 'success',
                    text: __('Event submitted successfully!', 'mayo-events-manager')
                });

                // Reset form - preserve service_body if only one is configured
                const defaultIds = serviceBodySettings.default_service_bodies?.split(',').map(id => id.trim()).filter(id => id);
                const preservedServiceBody = (defaultIds && defaultIds.length === 1) ? defaultIds[0] : '';

                console.log('Form reset - serviceBodySettings:', serviceBodySettings);
                console.log('Form reset - defaultIds:', defaultIds);
                console.log('Form reset - preservedServiceBody:', preservedServiceBody);

                setFormData({
                    event_name: '',
                    event_type: '',
                    event_start_date: getTodayLocalDate(),
                    event_end_date: getTodayLocalDate(),
                    event_start_time: '',
                    event_end_time: '',
                    timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
                    description: '',
                    flyer: null,
                    location_name: '',
                    location_address: '',
                    location_details: '',
                    categories: [],
                    tags: [],
                    service_body: preservedServiceBody,
                    email: '',
                    contact_name: '',
                    phone: '',
                    recurring_pattern: {
                        type: 'none',
                        interval: 1,
                        weekdays: [],
                        endDate: '',
                        monthlyType: 'date',
                        monthlyDate: '',
                        monthlyWeekday: ''
                    }
                });
                setUploadType(null);
            } else {
                throw new Error(result.message || __('Failed to submit event', 'mayo-events-manager'));
            }
        } catch (error) {
            // Remove console.error
            setMessage({
                type: 'error',
                text: error.message || __('Error submitting form', 'mayo-events-manager')
            });
        } finally {
            setIsSubmitting(false);
            // Each form token is single-use; get a fresh one for the next submit.
            if (requestSent) {
                submissionGuard.refresh();
            }
        }
    };

    const handleChange = (e) => {
        const { name, value, files } = e.target;
        
        if (files && files[0]) {
            const file = files[0];
            // Immediate validation of file type
            const allowedTypes = ['image/jpeg', 'image/png', 'image/gif'];
            const fileExtension = file.name.split('.').pop().toLowerCase();
            const allowedExtensions = ['jpg', 'jpeg', 'png', 'gif'];
            
            // Immediately reject if not an allowed type
            if (!allowedTypes.includes(file.type) || !allowedExtensions.includes(fileExtension)) {
                setMessage({
                    type: 'error',
                    text: __('The selected file is not a valid image, so one will not be submitted.  Please use a valid image file (JPG, PNG, or GIF)', 'mayo-events-manager')
                });
                e.target.value = ''; // Clear the file input
                setFormData(prev => ({
                    ...prev,
                    flyer: null
                }));
                setUploadType(null);
                return;
            }

            // If it passes initial validation, verify it's actually an image
            const reader = new FileReader();
            reader.onload = (event) => {
                const img = new Image();
                img.onload = () => {
                    // Valid image file
                    setUploadType('image');
                    setFormData(prev => ({
                        ...prev,
                        flyer: file
                    }));
                    setMessage(null); // Clear any previous error messages
                };
                img.onerror = () => {
                    // Not a valid image
                    setMessage({
                        type: 'error',
                        text: __('The selected file is not a valid image, so one will not be submitted.  Please choose a valid image file (JPG, PNG, or GIF)', 'mayo-events-manager')
                    });
                    e.target.value = ''; // Clear the file input
                    setFormData(prev => ({
                        ...prev,
                        flyer: null
                    }));
                    setUploadType(null);
                };
                img.src = event.target.result;
            };
            reader.onerror = () => {
                setMessage({
                    type: 'error',
                    text: __('Error reading the file', 'mayo-events-manager')
                });
                e.target.value = ''; // Clear the file input
                setFormData(prev => ({
                    ...prev,
                    flyer: null
                }));
                setUploadType(null);
            };
            reader.readAsDataURL(file);
        } else {
            if (name === 'event_start_date') {
                setFormData(prev => {
                    // Keep end date matching start unless the user has set a different end date
                    const shouldSyncEnd =
                        !prev.event_end_date || prev.event_end_date === prev.event_start_date;
                    return {
                        ...prev,
                        event_start_date: value,
                        event_end_date: shouldSyncEnd ? value : prev.event_end_date
                    };
                });
                return;
            }
            setFormData(prev => ({
                ...prev,
                [name]: value
            }));
        }
    };

    const handleservice_bodyChange = (event) => {
        setFormData(prev => ({
            ...prev,
            service_body: event.target.value
        }));
    };

    const clearUploads = () => {
        setFormData(prev => ({
            ...prev,
            flyer: null
        }));
        setUploadType(null);
    };

    // Update form field rendering to use dynamic required attribute
    const isFieldRequired = (fieldName) => {
        return allRequiredFields.includes(fieldName);
    };

    // Update recurring pattern
    const updateRecurringPattern = (updates) => {
        setFormData(prev => ({
            ...prev,
            recurring_pattern: { ...prev.recurring_pattern, ...updates }
        }));
    };

    // Weekday options for recurring events
    const weekdays = [
        { value: 0, label: __('Sunday', 'mayo-events-manager') },
        { value: 1, label: __('Monday', 'mayo-events-manager') },
        { value: 2, label: __('Tuesday', 'mayo-events-manager') },
        { value: 3, label: __('Wednesday', 'mayo-events-manager') },
        { value: 4, label: __('Thursday', 'mayo-events-manager') },
        { value: 5, label: __('Friday', 'mayo-events-manager') },
        { value: 6, label: __('Saturday', 'mayo-events-manager') }
    ];

    // Week number options for monthly recurring events
    const weekNumbers = [
        { value: '1', label: __('First', 'mayo-events-manager') },
        { value: '2', label: __('Second', 'mayo-events-manager') },
        { value: '3', label: __('Third', 'mayo-events-manager') },
        { value: '4', label: __('Fourth', 'mayo-events-manager') },
        { value: '5', label: __('Fifth', 'mayo-events-manager') },
        { value: '-1', label: __('Last', 'mayo-events-manager') }
    ];

    if (error) return <div className="mayo-error">{error}</div>;

    return (
        <div className="mayo-event-form">
            <form onSubmit={handleSubmit}>
                {submissionGuard.honeypotField}
                <div className="mayo-form-field">
                    <label htmlFor="event_name">
                        {__('Event Name', 'mayo-events-manager')} {isFieldRequired('event_name') && '*'}
                    </label>
                    <input
                        type="text"
                        id="event_name"
                        name="event_name"
                        value={formData.event_name}
                        onChange={handleChange}
                        required={isFieldRequired('event_name')}
                    />
                </div>

                <div className="mayo-form-field">
                    <label htmlFor="event_type">
                        {__('Event Type', 'mayo-events-manager')} {isFieldRequired('event_type') && '*'}
                    </label>
                    <select
                        id="event_type"
                        name="event_type"
                        value={formData.event_type}
                        onChange={handleChange}
                        required={isFieldRequired('event_type')}
                    >
                        <option value="">{__('Select Event Type', 'mayo-events-manager')}</option>
                        <option value="Service">{__('Service', 'mayo-events-manager')}</option>
                        <option value="Activity">{__('Activity', 'mayo-events-manager')}</option>
                        <option value="Celebration">{__('Celebration', 'mayo-events-manager')}</option>
                    </select>
                </div>

                {shouldShowServiceBodyField() && (
                    <div className="mayo-form-field">
                        <label htmlFor="service_body">{__('Service Body', 'mayo-events-manager')} *</label>
                        <select
                            id="service_body"
                            name="service_body"
                            value={formData.service_body}
                            onChange={handleservice_bodyChange}
                            required
                        >
                            <option value="">{__('Select a service body', 'mayo-events-manager')}</option>
                            {shouldShowUnaffiliated() && (
                                <option value="0">{__('Unaffiliated (0)', 'mayo-events-manager')}</option>
                            )}
                            {getFilteredServiceBodies().map((body) => (
                                <option key={body.id} value={body.id}>
                                    {body.name} ({body.id})
                                </option>
                            ))}
                        </select>
                    </div>
                )}

                <div className="mayo-form-field">
                    <label htmlFor="contact_name">{__('Point of Contact Name (Private)', 'mayo-events-manager')} *</label>
                    <input
                        type="text"
                        id="contact_name"
                        name="contact_name"
                        value={formData.contact_name}
                        onChange={handleChange}
                        required
                        placeholder={__('Your name (will not be displayed publicly)', 'mayo-events-manager')}
                    />
                </div>

                <div className="mayo-form-field">
                    <label htmlFor="email">{__('Point of Contact Email (Private)', 'mayo-events-manager')} *</label>
                    <input
                        type="email"
                        id="email"
                        name="email"
                        value={formData.email}
                        onChange={handleChange}
                        required
                        placeholder={__('Your email address (will not be displayed publicly)', 'mayo-events-manager')}
                    />
                </div>

                {showPhone && (
                    <div className="mayo-form-field">
                        <label htmlFor="phone">
                            {__('Point of Contact Phone (Private)', 'mayo-events-manager')} {isFieldRequired('phone') && '*'}
                        </label>
                        <input
                            type="tel"
                            id="phone"
                            name="phone"
                            value={formData.phone}
                            onChange={handleChange}
                            required={isFieldRequired('phone')}
                            placeholder={__('Your phone number (will not be displayed publicly)', 'mayo-events-manager')}
                        />
                    </div>
                )}

                <div className="mayo-datetime-group">
                    <div className="mayo-form-field">
                        <label>{__('Start Date/Time', 'mayo-events-manager')} *</label>
                        <div className="mayo-datetime-inputs">
                            <input
                                type="date"
                                id="event_start_date"
                                name="event_start_date"
                                value={formData.event_start_date}
                                onChange={handleChange}
                                required
                            />
                            <TimeField
                                id="event_start_time"
                                name="event_start_time"
                                value={formData.event_start_time}
                                format={timeFormat}
                                onChange={handleChange}
                                required
                            />
                        </div>
                    </div>

                    <div className="mayo-form-field">
                        <label>{__('End Date/Time', 'mayo-events-manager')} *</label>
                        <div className="mayo-datetime-inputs">
                            <input
                                type="date"
                                id="event_end_date"
                                name="event_end_date"
                                value={formData.event_end_date}
                                onChange={handleChange}
                            />
                            <TimeField
                                id="event_end_time"
                                name="event_end_time"
                                value={formData.event_end_time}
                                format={timeFormat}
                                onChange={handleChange}
                                required
                            />
                        </div>
                    </div>
                </div>

                <div className="mayo-form-field">
                    <label htmlFor="timezone">
                        {__('Timezone', 'mayo-events-manager')} {isFieldRequired('timezone') && '*'}
                    </label>
                    <select
                        id="timezone"
                        name="timezone"
                        value={formData.timezone}
                        onChange={handleChange}
                        required={isFieldRequired('timezone')}
                    >
                        {Object.entries(getTimezonesByRegion()).map(([region, timezones]) => (
                            <optgroup key={region} label={region}>
                                {timezones.map(tz => (
                                    <option key={tz.value} value={tz.value}>
                                        {tz.label}
                                    </option>
                                ))}
                            </optgroup>
                        ))}
                    </select>
                </div>

                <div className="mayo-form-field">
                    <label>{__('Recurring Pattern', 'mayo-events-manager')}</label>
                    <div className="mayo-recurring-pattern">
                        <select
                            value={formData.recurring_pattern.type}
                            onChange={(e) => {
                                const type = e.target.value;
                                updateRecurringPattern({
                                    type,
                                    // Reset other fields when changing type
                                    interval: 1,
                                    weekdays: [],
                                    endDate: '',
                                    monthlyType: 'date',
                                    monthlyDate: type === 'monthly' ? getInitialMonthlyDate(formData.event_start_date) : '',
                                    monthlyWeekday: type === 'monthly' ? getInitialWeekdayPattern(formData.event_start_date) : ''
                                });
                                setShowRecurringOptions(type !== 'none');
                            }}
                        >
                            <option value="none">{__('No Recurrence', 'mayo-events-manager')}</option>
                            <option value="daily">{__('Daily', 'mayo-events-manager')}</option>
                            <option value="weekly">{__('Weekly', 'mayo-events-manager')}</option>
                            <option value="monthly">{__('Monthly', 'mayo-events-manager')}</option>
                            <option value="yearly">{__('Annually', 'mayo-events-manager')}</option>
                        </select>

                        {showRecurringOptions && (
                            <div className="mayo-recurring-options">
                                <div className="mayo-recurring-interval">
                                    <label>{__('Repeat every', 'mayo-events-manager')}</label>
                                    <input
                                        type="number"
                                        min="1"
                                        value={formData.recurring_pattern.interval}
                                        onChange={(e) => updateRecurringPattern({ interval: parseInt(e.target.value) })}
                                    />
                                    <span>
                                        {formData.recurring_pattern.type === 'daily' ? __('days', 'mayo-events-manager') :
                                         formData.recurring_pattern.type === 'weekly' ? __('weeks', 'mayo-events-manager') :
                                         formData.recurring_pattern.type === 'yearly' ? __('years', 'mayo-events-manager') : __('months', 'mayo-events-manager')}
                                    </span>
                                </div>

                                {formData.recurring_pattern.type === 'yearly' && (
                                    <p className="mayo-recurring-yearly-note">
                                        {__('Repeats on the same date as the event start date.', 'mayo-events-manager')}
                                    </p>
                                )}

                                {formData.recurring_pattern.type === 'weekly' && (
                                    <div className="mayo-weekday-controls">
                                        <label>{__('On these days', 'mayo-events-manager')}</label>
                                        {weekdays.map(day => (
                                            <label key={day.value} className="mayo-weekday-checkbox">
                                                <input
                                                    type="checkbox"
                                                    checked={formData.recurring_pattern.weekdays.includes(day.value)}
                                                    onChange={(e) => {
                                                        const newWeekdays = e.target.checked
                                                            ? [...formData.recurring_pattern.weekdays, day.value]
                                                            : formData.recurring_pattern.weekdays.filter(d => d !== day.value);
                                                        updateRecurringPattern({ weekdays: newWeekdays });
                                                    }}
                                                />
                                                {day.label}
                                            </label>
                                        ))}
                                    </div>
                                )}

                                {formData.recurring_pattern.type === 'monthly' && (
                                    <div className="mayo-monthly-pattern">
                                        <div className="mayo-monthly-type">
                                            <label>{__('Monthly Pattern', 'mayo-events-manager')}</label>
                                            <div className="mayo-radio-group">
                                                <label>
                                                    <input
                                                        type="radio"
                                                        name="monthlyType"
                                                        value="date"
                                                        checked={formData.recurring_pattern.monthlyType === 'date'}
                                                        onChange={() => updateRecurringPattern({
                                                            monthlyType: 'date',
                                                            monthlyDate: getInitialMonthlyDate(formData.event_start_date),
                                                            monthlyWeekday: ''
                                                        })}
                                                    />
                                                    {__('On a specific date', 'mayo-events-manager')}
                                                </label>
                                                <label>
                                                    <input
                                                        type="radio"
                                                        name="monthlyType"
                                                        value="weekday"
                                                        checked={formData.recurring_pattern.monthlyType === 'weekday'}
                                                        onChange={() => updateRecurringPattern({
                                                            monthlyType: 'weekday',
                                                            monthlyDate: '',
                                                            monthlyWeekday: getInitialWeekdayPattern(formData.event_start_date)
                                                        })}
                                                    />
                                                    {__('On a specific day', 'mayo-events-manager')}
                                                </label>
                                            </div>
                                        </div>

                                        {formData.recurring_pattern.monthlyType === 'date' && (
                                            <div className="mayo-monthly-date">
                                                <label>{__('Day of month', 'mayo-events-manager')}</label>
                                                <input
                                                    type="number"
                                                    min="1"
                                                    max="31"
                                                    value={formData.recurring_pattern.monthlyDate || getInitialMonthlyDate(formData.event_start_date)}
                                                    onChange={(e) => updateRecurringPattern({ monthlyDate: e.target.value })}
                                                />
                                            </div>
                                        )}

                                        {formData.recurring_pattern.monthlyType === 'weekday' && (
                                            <div className="mayo-monthly-weekday">
                                                <div className="mayo-week-select">
                                                    <label>{__('Week', 'mayo-events-manager')}</label>
                                                    <select
                                                        value={formData.recurring_pattern.monthlyWeekday?.split(',')[0] || '1'}
                                                        onChange={(e) => {
                                                            const currentDay = formData.recurring_pattern.monthlyWeekday?.split(',')[1] || '0';
                                                            updateRecurringPattern({ 
                                                                monthlyWeekday: `${e.target.value},${currentDay}` 
                                                            });
                                                        }}
                                                    >
                                                        {weekNumbers.map(week => (
                                                            <option key={week.value} value={week.value}>
                                                                {week.label}
                                                            </option>
                                                        ))}
                                                    </select>
                                                </div>
                                                <div className="mayo-day-select">
                                                    <label>{__('Day', 'mayo-events-manager')}</label>
                                                    <select
                                                        value={formData.recurring_pattern.monthlyWeekday?.split(',')[1] || '0'}
                                                        onChange={(e) => {
                                                            const currentWeek = formData.recurring_pattern.monthlyWeekday?.split(',')[0] || '1';
                                                            updateRecurringPattern({ 
                                                                monthlyWeekday: `${currentWeek},${e.target.value}` 
                                                            });
                                                        }}
                                                    >
                                                        {weekdays.map(day => (
                                                            <option key={day.value} value={day.value}>
                                                                {day.label}
                                                            </option>
                                                        ))}
                                                    </select>
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                )}

                                <div className="mayo-recurring-end-date">
                                    <label>{__('End Date (optional)', 'mayo-events-manager')}</label>
                                    <input
                                        type="date"
                                        value={formData.recurring_pattern.endDate}
                                        onChange={(e) => updateRecurringPattern({ endDate: e.target.value })}
                                    />
                                </div>
                            </div>
                        )}
                    </div>
                </div>

                <div className="mayo-form-field">
                    <label htmlFor="description">
                        {__('Description', 'mayo-events-manager')} {isFieldRequired('description') && '*'}
                    </label>
                    <textarea
                        id="description"
                        name="description"
                        value={formData.description}
                        onChange={handleChange}
                        required={isFieldRequired('description')}
                    />
                </div>

                <div className="mayo-form-field">
                    <label>
                        {__('Event Flyer', 'mayo-events-manager')} {isFieldRequired('flyer') && '*'}
                    </label>
                    <div className="mayo-upload-section">
                        {!uploadType && (
                            <>
                                <input
                                    type="file"
                                    id="flyer-upload"
                                    name="flyer"
                                    accept="image/*"
                                    onChange={handleChange}
                                    required={isFieldRequired('flyer')}
                                    className="mayo-file-input"
                                />
                                <label htmlFor="flyer-upload" className="mayo-upload-button">
                                    {__('Upload Flyer', 'mayo-events-manager')}
                                </label>
                                <p className="mayo-upload-info">
                                    {__('Supported file types: Images (.jpg, .jpeg, .png, .gif)', 'mayo-events-manager')}
                                    {isFieldRequired('flyer') && ' ' + __('(Required)', 'mayo-events-manager')}
                                </p>
                                {message && message.type === 'error' && message.text.includes('image') && (
                                    <p className="mayo-upload-error">
                                        {message.text}
                                    </p>
                                )}
                            </>
                        )}

                        {uploadType && (
                            <div className="mayo-upload-preview">
                                <p>
                                    {sprintf(
                                        /* translators: %s: filename */
                                        __('Selected: %s', 'mayo-events-manager'),
                                        formData.flyer?.name || __('No file selected', 'mayo-events-manager')
                                    )}
                                </p>
                                <button
                                    type="button"
                                    onClick={clearUploads}
                                    className="mayo-clear-upload"
                                >
                                    {__('Clear Upload', 'mayo-events-manager')}
                                </button>
                            </div>
                        )}
                    </div>
                </div>

                <div className="mayo-form-field">
                    <label htmlFor="location_name">{__('Location Name', 'mayo-events-manager')}</label>
                    <input
                        type="text"
                        id="location_name"
                        name="location_name"
                        value={formData.location_name}
                        onChange={handleChange}
                    />
                </div>

                <div className="mayo-form-field">
                    <label htmlFor="location_address">{__('Address', 'mayo-events-manager')}</label>
                    <input
                        type="text"
                        id="location_address"
                        name="location_address"
                        value={formData.location_address}
                        onChange={handleChange}
                    />
                </div>

                <div className="mayo-form-field">
                    <label htmlFor="location_details">{__('Location Details', 'mayo-events-manager')}</label>
                    <textarea
                        id="location_details"
                        name="location_details"
                        value={formData.location_details}
                        onChange={handleChange}
                        placeholder={__('Additional details about the location (e.g., parking, entrance info)', 'mayo-events-manager')}
                    />
                </div>

                {showCategories && categories.length > 0 && (
                    <div className="mayo-form-field">
                        <label>{__('Categories', 'mayo-events-manager')}</label>
                        <div className="mayo-taxonomy-list">
                            {categories.map(category => (
                                <label key={category?.id} className="mayo-taxonomy-item">
                                    <input
                                        type="checkbox"
                                        checked={formData.categories.includes(category?.id)}
                                        onChange={(e) => {
                                            const newCategories = e.target.checked
                                                ? [...formData.categories, category?.id]
                                                : formData.categories.filter(id => id !== category?.id);
                                            setFormData({...formData, categories: newCategories});
                                        }}
                                    />
                                    {category?.name ? decodeHtmlEntities(category.name) : __('Unnamed Category', 'mayo-events-manager')}
                                </label>
                            ))}
                        </div>
                    </div>
                )}

                {showTags && tags.length > 0 && (
                    <div className="mayo-form-field">
                        <label>{__('Tags', 'mayo-events-manager')}</label>
                        <div className="mayo-taxonomy-list">
                            {tags.map(tag => (
                                <label key={tag?.id || 'default'} className="mayo-taxonomy-item">
                                    <input
                                        type="checkbox"
                                        checked={formData.tags.includes(tag?.name)}
                                        onChange={(e) => {
                                            const newTags = e.target.checked
                                                ? [...formData.tags, tag?.name]
                                                : formData.tags.filter(name => name !== tag?.name);
                                            setFormData({...formData, tags: newTags});
                                        }}
                                    />
                                    {tag?.name ? decodeHtmlEntities(tag.name) : __('Unnamed Tag', 'mayo-events-manager')}
                                </label>
                            ))}
                        </div>
                    </div>
                )}

                <button
                    type="submit"
                    disabled={isSubmitting}
                    className="mayo-submit-button"
                >
                    {isSubmitting ? __('Submitting...', 'mayo-events-manager') : __('Submit Event', 'mayo-events-manager')}
                </button>

                {message && (
                    <div className={`mayo-message mayo-message-${message.type}`}>
                        {typeof message.text === 'string' ? message.text : __('An error occurred while submitting the form. Please try again.', 'mayo-events-manager')}
                    </div>
                )}
            </form>
        </div>
    );
};

export default EventForm; 