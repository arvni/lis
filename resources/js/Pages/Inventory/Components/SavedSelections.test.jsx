import { describe, it, expect, beforeEach, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import { act, renderHook } from '@testing-library/react';
import axios from 'axios';
import LotSelect from './LotSelect';
import LocationSelect from './LocationSelect';
import useLineItems from '../Transactions/Add/useLineItems';
import { lineFromExisting } from '../Transactions/Add/helpers';

vi.mock('axios');

// A line being edited arrives with what it was saved with; nothing on first
// load may wipe that, even when the lookup no longer offers it.
describe('editing a saved line keeps its selections', () => {
    beforeEach(() => {
        globalThis.route = vi.fn(() => '/api');
        axios.get.mockResolvedValue({ data: [] });
    });

    it('shows the saved lot and does not clear it on load', async () => {
        const onChange = vi.fn();
        const saved = lineFromExisting({
            id: 5,
            item_id: 1,
            unit_id: 1,
            quantity: 2,
            lot_number: 'LOT-7',
            brand: 'Acme',
        });

        render(<LotSelect itemId={1} storeId={1} value={saved._lot} onChange={onChange} />);

        expect(screen.getByRole('combobox')).toHaveValue('LOT-7 · Acme');
        await waitFor(() => expect(axios.get).toHaveBeenCalled(), { timeout: 1000 });
        expect(onChange).not.toHaveBeenCalled();
    });

    it('clears the lot once the item changes', async () => {
        const onChange = vi.fn();
        const { rerender } = render(
            <LotSelect
                itemId={1}
                storeId={1}
                value={{ lot_number: 'LOT-7' }}
                onChange={onChange}
            />,
        );

        rerender(
            <LotSelect
                itemId={2}
                storeId={1}
                value={{ lot_number: 'LOT-7' }}
                onChange={onChange}
            />,
        );

        expect(onChange).toHaveBeenCalledWith(null);
    });

    it('keeps a saved location the lookup no longer lists', async () => {
        const onChange = vi.fn();
        axios.get.mockResolvedValue({ data: [{ id: 2, label: 'Shelf B' }] });

        render(
            <LocationSelect
                storeId={1}
                itemId={1}
                transactionType="EXPORT"
                value={{ id: 9, label: 'Fridge 1' }}
                onChange={onChange}
            />,
        );

        await waitFor(() => expect(axios.get).toHaveBeenCalled());
        expect(screen.getByRole('combobox')).toHaveValue('Fridge 1');
        expect(onChange).not.toHaveBeenCalled();
    });
});

describe('useLineItems', () => {
    const lines = () => [
        lineFromExisting({ id: 1, item_id: 1, unit_id: 1, quantity: 1, lot_number: 'A' }),
        lineFromExisting({ id: 2, item_id: 2, unit_id: 1, quantity: 1, lot_number: 'B' }),
    ];

    it('applies changes reported together to every line', () => {
        const setData = vi.fn();
        const { result } = renderHook(() =>
            useLineItems({ initialLines: lines(), setData, isEntry: false }),
        );

        act(() => {
            result.current.updateLine(0, 'quantity', 3);
            result.current.updateLine(1, 'quantity', 4);
        });

        expect(result.current.lineItems.map((l) => l.quantity)).toEqual([3, 4]);
        expect(setData).toHaveBeenLastCalledWith(
            'lines',
            expect.arrayContaining([
                expect.objectContaining({ id: 1, quantity: 3 }),
                expect.objectContaining({ id: 2, quantity: 4 }),
            ]),
        );
    });

    it('keeps the line id when a line is unlocked', () => {
        const { result } = renderHook(() =>
            useLineItems({ initialLines: lines(), setData: vi.fn(), isEntry: false }),
        );

        act(() => result.current.unlockLine(1));

        expect(result.current.lineItems[1].id).toBe(2);
        expect(result.current.lineItems[1].item_id).toBeNull();
    });
});
