import { useState, useMemo } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import EventModal from './EventModal';
import { useEventProvider } from '../providers/EventProvider';
import { convertToUnicode, monthNames as shortMonthNames } from '../../util';
import { getCalendarWeeks, getEventDateSpan, layoutWeek, formatMultiDayRange, toDateKey } from './calendarLayout';

const CalendarView = ({ events, timeFormat, currentDate: currentDateProp, onMonthChange, loading }) => {
    // The displayed month is controlled by the parent (EventList) so that it
    // survives re-renders and remounts triggered by filter changes. Fall back
    // to internal state only when no controlled value is supplied.
    const [internalDate, setInternalDate] = useState(new Date());
    const currentDate = currentDateProp instanceof Date ? currentDateProp : internalDate;
    const [selectedEvent, setSelectedEvent] = useState(null);
    const [hoveredEvent, setHoveredEvent] = useState(null);
    const [tooltipPosition, setTooltipPosition] = useState({ x: 0, y: 0 });
    const { getServiceBodyName } = useEventProvider();

    // Generate dynamic CSS classes for an event. `segment` is the week's bar
    // for a multi-day event (from layoutWeek), absent for single-day events.
    const getEventClasses = (event, segment) => {
        const classes = ['mayo-calendar-event'];

        // Multi-day event classes: start/end mark the bar that holds the
        // event's first/last day; a bar holding neither is a middle week.
        if (segment) {
            classes.push('mayo-multi-day-event');
            if (segment.isStart) {
                classes.push('mayo-multi-day-start');
            }
            if (segment.isEnd) {
                classes.push('mayo-multi-day-end');
            }
            if (!segment.isStart && !segment.isEnd) {
                classes.push('mayo-multi-day-middle');
            }
        }

        // Category classes
        event.categories.forEach(cat => {
            classes.push(`mayo-event-category-${convertToUnicode(cat.name).toLowerCase().replace(/\s+/g, '-')}`);
        });

        // Tag classes
        event.tags.forEach(tag => {
            classes.push(`mayo-event-tag-${convertToUnicode(tag.name).toLowerCase().replace(/\s+/g, '-')}`);
        });

        // Event type class
        if (event.meta.event_type) {
            classes.push(`mayo-event-type-${convertToUnicode(event.meta.event_type).toLowerCase().replace(/\s+/g, '-')}`);
        }

        // Service body class
        if (event.meta.service_body) {
            const sourceId = event.source_id || 'local';
            const serviceBodyName = getServiceBodyName(event.meta.service_body, sourceId);
            classes.push(`mayo-event-service-body-${convertToUnicode(serviceBodyName).toLowerCase().replace(/\s+/g, '-')}`);
        }

        return classes.join(' ');
    };

    // The displayed month
    const year = currentDate.getFullYear();
    const month = currentDate.getMonth();

    const monthNames = [
        __('January', 'mayo-events-manager'),
        __('February', 'mayo-events-manager'),
        __('March', 'mayo-events-manager'),
        __('April', 'mayo-events-manager'),
        __('May', 'mayo-events-manager'),
        __('June', 'mayo-events-manager'),
        __('July', 'mayo-events-manager'),
        __('August', 'mayo-events-manager'),
        __('September', 'mayo-events-manager'),
        __('October', 'mayo-events-manager'),
        __('November', 'mayo-events-manager'),
        __('December', 'mayo-events-manager')
    ];

    const weekDays = [
        __('Sun', 'mayo-events-manager'),
        __('Mon', 'mayo-events-manager'),
        __('Tue', 'mayo-events-manager'),
        __('Wed', 'mayo-events-manager'),
        __('Thu', 'mayo-events-manager'),
        __('Fri', 'mayo-events-manager'),
        __('Sat', 'mayo-events-manager')
    ];

    // Lay out each visible week: multi-day events as bars spanning the days
    // they cover, single-day events inside their day cell. [#345]
    const weeks = useMemo(() => (
        getCalendarWeeks(year, month).map(days => ({
            days,
            ...layoutWeek(days, events),
        }))
    ), [year, month, events]);

    const formatTime = (time) => {
        if (!time) return '';

        const [hours, minutes] = time.split(':');
        const hour = parseInt(hours, 10);

        if (timeFormat === '24hour') {
            return time;
        }

        const ampm = hour >= 12 ? 'pm' : 'am';
        const hour12 = hour % 12 || 12;
        return `${hour12}:${minutes}${ampm}`;
    };

    // Decode HTML entities for plain text display
    const decodeHtmlEntities = (text) => {
        const textarea = document.createElement('textarea');
        textarea.innerHTML = text;
        return textarea.value;
    };

    // Build tooltip data for an event
    const getEventTooltipData = (event) => {
        const data = {
            title: decodeHtmlEntities(event.title.rendered.replace(/<[^>]*>/g, '')),
            dateRange: null,
            time: null,
            location: null,
            eventType: null,
            serviceBody: null
        };

        // Time. A multi-day event shows its full start and end so every day
        // of the bar tells the same story.
        if (getEventDateSpan(event)?.isMultiDay) {
            data.dateRange = formatMultiDayRange(event, formatTime, weekDays, shortMonthNames);
        } else if (event.meta.event_start_time) {
            data.time = formatTime(event.meta.event_start_time);
            if (event.meta.event_end_time) {
                data.time += ' - ' + formatTime(event.meta.event_end_time);
            }
        }

        // Location
        if (event.meta.location_name) {
            data.location = event.meta.location_name;
        }

        // Event type
        if (event.meta.event_type) {
            data.eventType = event.meta.event_type;
        }

        // Service body
        if (event.meta.service_body) {
            const sourceId = event.source_id || 'local';
            const serviceBodyName = getServiceBodyName(event.meta.service_body, sourceId);
            if (serviceBodyName && serviceBodyName !== event.meta.service_body) {
                data.serviceBody = serviceBodyName;
            }
        }

        return data;
    };

    const goToPreviousMonth = () => {
        const newDate = new Date(year, month - 1, 1);
        setInternalDate(newDate);
        if (onMonthChange) {
            onMonthChange(newDate);
        }
    };

    const goToNextMonth = () => {
        const newDate = new Date(year, month + 1, 1);
        setInternalDate(newDate);
        if (onMonthChange) {
            onMonthChange(newDate);
        }
    };

    const goToToday = () => {
        const newDate = new Date();
        setInternalDate(newDate);
        if (onMonthChange) {
            onMonthChange(newDate);
        }
    };

    const handleEventClick = (event) => {
        setSelectedEvent(event);
    };

    const handleCloseModal = () => {
        setSelectedEvent(null);
    };

    const handleMouseEnter = (event, e) => {
        const rect = e.currentTarget.getBoundingClientRect();
        setTooltipPosition({
            x: rect.left + window.scrollX,
            y: rect.bottom + window.scrollY + 4
        });
        setHoveredEvent(event);
    };

    const handleMouseLeave = () => {
        setHoveredEvent(null);
    };

    const todayKey = toDateKey(new Date());

    const renderEventContent = (event, showTime) => (
        <>
            {showTime && event.meta.event_start_time && (
                <span className="event-time">
                    {formatTime(event.meta.event_start_time)}
                </span>
            )}
            <span
                className="event-title"
                dangerouslySetInnerHTML={{ __html: event.title.rendered }}
            />
        </>
    );

    const eventHandlers = (event) => ({
        onClick: () => handleEventClick(event),
        onMouseEnter: (e) => handleMouseEnter(event, e),
        onMouseLeave: handleMouseLeave,
    });

    const calendarWeeks = weeks.map(({ days, segments, laneCount, singleDayEvents }) => {
        // Columns covered by a bar count as having events.
        const coveredCols = new Set();
        segments.forEach(({ startCol, span }) => {
            for (let col = startCol; col < startCol + span; col++) coveredCols.add(col);
        });

        // Row 1: dates. Then one row per lane of bars. Last row: single-day events.
        const gridTemplateRows = laneCount > 0
            ? `auto repeat(${laneCount}, auto) 1fr`
            : 'auto 1fr';

        return (
            <div
                key={toDateKey(days[0])}
                className="mayo-calendar-week"
                style={{ gridTemplateRows }}
            >
                {days.map((date, col) => {
                    const dateKey = toDateKey(date);
                    const dayEvents = singleDayEvents[col];
                    const classNames = ['mayo-calendar-day'];
                    if (date.getMonth() !== month) classNames.push('outside-month');
                    if (dateKey === todayKey) classNames.push('today');
                    if (dayEvents.length > 0 || coveredCols.has(col)) classNames.push('has-events');

                    return (
                        <div
                            key={dateKey}
                            className={classNames.join(' ')}
                            style={{ gridColumn: col + 1 }}
                        >
                            <span className="mayo-calendar-date">{date.getDate()}</span>
                            <div className="mayo-calendar-events">
                                {dayEvents.map((event, index) => (
                                    <div
                                        key={`${event.id}-${index}`}
                                        className={getEventClasses(event)}
                                        {...eventHandlers(event)}
                                    >
                                        {renderEventContent(event, true)}
                                    </div>
                                ))}
                            </div>
                        </div>
                    );
                })}
                {segments.map((segment, index) => (
                    <div
                        key={`span-${segment.event.id}-${segment.event.meta.event_start_date}-${index}`}
                        className={`${getEventClasses(segment.event, segment)} mayo-calendar-span`}
                        style={{
                            gridColumn: `${segment.startCol + 1} / span ${segment.span}`,
                            gridRow: segment.lane + 2,
                        }}
                        {...eventHandlers(segment.event)}
                    >
                        {renderEventContent(segment.event, segment.isStart)}
                    </div>
                ))}
            </div>
        );
    });

    return (
        <>
            <div className="mayo-calendar">
                <div className="mayo-calendar-header">
                    <button
                        onClick={goToPreviousMonth}
                        title={__('Previous Month', 'mayo-events-manager')}
                    >
                        <span className="dashicons dashicons-arrow-left-alt2"></span>
                    </button>
                    <h2>{monthNames[month]} {year}</h2>
                    <div className="mayo-calendar-header-right">
                        <button
                            onClick={goToToday}
                            className="mayo-calendar-today-button"
                            title={__('Go to Today', 'mayo-events-manager')}
                        >
                            {__('Today', 'mayo-events-manager')}
                        </button>
                        <button
                            onClick={goToNextMonth}
                            title={__('Next Month', 'mayo-events-manager')}
                        >
                            <span className="dashicons dashicons-arrow-right-alt2"></span>
                        </button>
                    </div>
                </div>
                <div className={`mayo-calendar-grid${loading ? ' loading' : ''}`}>
                    <div className="mayo-calendar-weekdays">
                        {weekDays.map(day => (
                            <div key={day} className="mayo-calendar-weekday">{day}</div>
                        ))}
                    </div>
                    <div className="mayo-calendar-days">
                        {calendarWeeks}
                    </div>
                    {loading && (
                        <div className="mayo-calendar-loading">
                            <span>{__('Loading events...', 'mayo-events-manager')}</span>
                        </div>
                    )}
                </div>
            </div>
            {selectedEvent && (
                <EventModal
                    event={selectedEvent}
                    timeFormat={timeFormat}
                    onClose={handleCloseModal}
                />
            )}
            {hoveredEvent && (
                <div
                    className="mayo-calendar-tooltip"
                    style={{
                        position: 'absolute',
                        left: tooltipPosition.x,
                        top: tooltipPosition.y
                    }}
                >
                    {(() => {
                        const data = getEventTooltipData(hoveredEvent);
                        return (
                            <>
                                <div className="mayo-tooltip-title">{data.title}</div>
                                {data.dateRange && (
                                    <div className="mayo-tooltip-row">
                                        <span className="dashicons dashicons-calendar-alt"></span>
                                        {data.dateRange}
                                    </div>
                                )}
                                {data.time && (
                                    <div className="mayo-tooltip-row">
                                        <span className="dashicons dashicons-clock"></span>
                                        {data.time}
                                    </div>
                                )}
                                {data.location && (
                                    <div className="mayo-tooltip-row">
                                        <span className="dashicons dashicons-location"></span>
                                        {data.location}
                                    </div>
                                )}
                                {data.eventType && (
                                    <div className="mayo-tooltip-row">
                                        <span className="dashicons dashicons-tag"></span>
                                        {data.eventType}
                                    </div>
                                )}
                                {data.serviceBody && (
                                    <div className="mayo-tooltip-row">
                                        <span className="dashicons dashicons-groups"></span>
                                        {data.serviceBody}
                                    </div>
                                )}
                            </>
                        );
                    })()}
                </div>
            )}
        </>
    );
};

export default CalendarView;
