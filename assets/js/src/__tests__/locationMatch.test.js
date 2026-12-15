import { addressKey, findSuggestions } from '../locationMatch';

describe('addressKey', () => {
    it('normalizes house number, direction and street word', () => {
        expect(addressKey('245 Maple Street #5, Manchester NH')).toBe('245 maple');
        expect(addressKey('12 North Main St')).toBe('12 n main');
        expect(addressKey('12 N. Main St.')).toBe('12 n main');
        expect(addressKey('Community Center')).toBe('');
        expect(addressKey(undefined)).toBe('');
    });
});

describe('findSuggestions', () => {
    const locations = [
        { id: 1, name: 'Grace Church', address: '245 Maple Street' },
        { id: 2, name: 'Town Hall', address: '' },
    ];

    it('matches by address key or by name', () => {
        expect(findSuggestions(locations, 'Some Hall', '245 Maple St Rm 5').map((l) => l.id)).toEqual([1]);
        expect(findSuggestions(locations, 'town hall', 'unknown').map((l) => l.id)).toEqual([2]);
        expect(findSuggestions(locations, 'Nowhere', '99 Oak Ave')).toEqual([]);
    });
});
