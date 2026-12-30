/**
 * Near-match helpers for saved locations (#350).
 */

/**
 * Normalize an address to "house-number [direction] street-word",
 * e.g. "245 Maple Street #5, Manchester" => "245 maple".
 *
 * @param {string} address Typed address.
 * @returns {string} Key, or '' when the address has no leading house number.
 */
export const addressKey = (address) => {
    const normalized = String(address || '')
        .toLowerCase()
        .replace(/[^a-z0-9\s]/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();
    const match = normalized.match(/^(\d+)\s+((?:n|s|e|w|north|south|east|west)\s+)?([a-z0-9]+)/);
    if (!match) return '';
    const direction = match[2] ? `${match[2].trim()[0]} ` : ''; // "N" and "North" are alike
    return `${match[1]} ${direction}${match[3]}`;
};

/**
 * Saved locations that look like the typed venue: same house number and street name, or the same name.
 *
 * @param {Array<{id: number, name: string, address: string}>} locations Saved locations.
 * @param {string} name    Typed venue name.
 * @param {string} address Typed venue address.
 * @returns {Array} Matching locations.
 */
export const findSuggestions = (locations, name, address) => {
    const key = addressKey(address);
    const wanted = String(name || '').trim().toLowerCase();
    return locations.filter((location) =>
        (key !== '' && addressKey(location.address) === key) ||
        (wanted !== '' && String(location.name).toLowerCase() === wanted)
    );
};
