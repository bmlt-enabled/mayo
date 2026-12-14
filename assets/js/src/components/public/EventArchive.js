import { useState, useEffect } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { formatTimezone, apiFetch, getEventLink } from '../../util'; // Import the helper function
import { useEventProvider } from '../providers/EventProvider';
import { getUserTimezone } from '../../timezones';

const EventArchive = () => {
    const [events, setEvents] = useState([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);
    const { getServiceBodyName } = useEventProvider();

    // Get user's current timezone
    const userTimezone = getUserTimezone();

    useEffect(() => {
        const fetchEvents = async () => {
            try {
                const endpoint = `/events?archive=true`
                    + `&timezone=${encodeURIComponent(userTimezone)}`
                    + `&current_time=${encodeURIComponent(new Date().toISOString())}`;
                const response = await apiFetch(endpoint);
                
                // Ensure we have a valid response and it's an array
                if (response && Array.isArray(response)) {
                    setEvents(response);
                } else if (response && response.events && Array.isArray(response.events)) {
                    setEvents(response.events);
                } else {
                    console.warn('Unexpected API response format:', response);
                    setEvents([]);
                }
            } catch (err) {
                console.error('Error fetching events:', err);
                setError(__('Failed to load events', 'mayo-events-manager'));
                setEvents([]);
            } finally {
                setLoading(false);
            }
        };

        fetchEvents();
    }, []);

    if (loading) return <div>{__('Loading events...', 'mayo-events-manager')}</div>;
    if (error) return <div className="mayo-error">{error}</div>;
    if (!events.length) return <div className="mayo-no-events">{__('No archived events found.', 'mayo-events-manager')}</div>;

    return (
        <div className="mayo-archive-container">
            <div className="mayo-archive-content">
                <header className="mayo-archive-header">
                    <h1 className="mayo-archive-title">{__('Events', 'mayo-events-manager')}</h1>
                </header>

                <div className="mayo-archive-events">
                    {events.map(event => {
                        return (
                            <article key={event.id} className="mayo-archive-event">
                                <div className="mayo-archive-event-content">
                                    {event.featured_image && (
                                        <div className="mayo-archive-event-image">
                                            <a href={event.featured_image} target="_blank" rel="noopener noreferrer">
                                                <img src={event.featured_image} alt={event.title.rendered} />
                                            </a>
                                        </div>
                                    )}

                                    <div className="mayo-archive-event-details">
                                        <h2 className="mayo-archive-event-title">
                                            <a href={getEventLink(event)} dangerouslySetInnerHTML={{ __html: event.title.rendered }} />
                                        </h2>

                                        <div className="mayo-archive-event-meta">
                                            {event.meta.event_type && (
                                                <div className="mayo-archive-event-type">
                                                    <strong>{__('Type:', 'mayo-events-manager')}</strong> {event.meta.event_type}
                                                </div>
                                            )}

                                            <div className="mayo-archive-event-datetime">
                                                <strong>{__('When:', 'mayo-events-manager')}</strong>{' '}
                                                {event.meta.event_start_date}
                                                {event.meta.event_start_time && ` ${__('at', 'mayo-events-manager')} ${event.meta.event_start_time}`}
                                                {(event.meta.event_end_date || event.meta.event_end_time) && ' - '}
                                                {event.meta.event_end_date}
                                                {event.meta.event_end_time && ` ${__('at', 'mayo-events-manager')} ${event.meta.event_end_time}`}
                                                {event.meta.timezone && ` (${formatTimezone(event.meta.timezone)})`}
                                            </div>

                                            {(event.meta.location_name || event.meta.location_address) && (
                                                <div className="mayo-archive-event-location">
                                                    <strong>{__('Where:', 'mayo-events-manager')}</strong>{' '}
                                                    {event.meta.location_name}
                                                    {event.meta.location_name && event.meta.location_address && ', '}
                                                    {event.meta.location_address}
                                                </div>
                                            )}

                                            {event.categories?.length > 0 && (
                                                <div className="mayo-archive-event-categories">
                                                    {event.categories.map(cat => (
                                                        <span key={cat.id} className="mayo-event-category">
                                                            {cat.name}
                                                        </span>
                                                    ))}
                                                </div>
                                            )}

                                            {event.tags?.length > 0 && (
                                                <div className="mayo-archive-event-tags">
                                                    {event.tags.map(tag => (
                                                        <span key={tag.id} className="mayo-event-tag">
                                                            {tag.name}
                                                        </span>
                                                    ))}
                                                </div>
                                            )}
                                        </div>

                                        <div 
                                            className="mayo-archive-event-excerpt"
                                            dangerouslySetInnerHTML={{ __html: event.content.rendered }}
                                        />

                                        {event.meta.service_body && (
                                            <p><strong>{__('Service Body:', 'mayo-events-manager')}</strong> {getServiceBodyName(event.meta.service_body)}</p>
                                        )}

                                        <a href={getEventLink(event)} className="mayo-archive-event-link">
                                            {__('View Event Details', 'mayo-events-manager')}
                                        </a>
                                    </div>
                                </div>
                            </article>
                        );
                    })}
                </div>
            </div>
        </div>
    );
};

export default EventArchive; 