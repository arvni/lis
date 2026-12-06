import { describe, it, expect, beforeEach, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import axios from 'axios';
import TransactionEdit from './Edit';

vi.mock('axios');

let pageProps = {};

vi.mock('@inertiajs/react', async () => {
    const { useState } = await vi.importActual('react');

    return {
        Head: () => null,
        router: { visit: vi.fn() },
        usePage: () => ({ props: pageProps }),
        useForm: (initial) => {
            const [data, setDataState] = useState(initial);

            return {
                data,
                setData: (keyOrFn, value) =>
                    setDataState((current) =>
                        typeof keyOrFn === 'function'
                            ? keyOrFn(current)
                            : { ...current, [keyOrFn]: value },
                    ),
                put: vi.fn(),
                processing: false,
                errors: {},
            };
        },
    };
});

vi.mock('@/Components/PageHeader', () => ({ default: ({ title }) => <h1>{title}</h1> }));

const box = { id: 2, name: 'Box', abbreviation: 'box' };
const item = { id: 1, name: 'Pipette Tips', item_code: 'TIPS', default_unit_id: 1 };
const fridge = { id: 9, label: 'Fridge 1' };

const transaction = (type, line) => ({
    id: 10,
    reference_number: 'TXN-10',
    transaction_type: type,
    status: 'APPROVED',
    transaction_date: '2026-12-01',
    store_id: 1,
    supplier: null,
    lines: [
        {
            id: 77,
            item_id: 1,
            unit_id: 2,
            quantity: '2.000000',
            item,
            unit: box,
            location: fridge,
            store_location_id: 9,
            lot_number: 'LOT-7',
            brand: 'Acme',
            ...line,
        },
    ],
});

describe('editing an approved transaction', () => {
    beforeEach(() => {
        axios.get.mockResolvedValue({ data: [] });
    });

    it('shows the lot, brand and location an export line was saved with', async () => {
        pageProps = { transaction: transaction('EXPORT', {}), stores: [{ id: 1, name: 'Main' }] };

        render(<TransactionEdit />);

        await waitFor(() => expect(axios.get).toHaveBeenCalled());
        expect(screen.getByDisplayValue('LOT-7 · Acme')).toBeInTheDocument();
        expect(screen.getByDisplayValue('Fridge 1')).toBeInTheDocument();
        expect(
            screen.getByLabelText(/Reason for changing an approved transaction/),
        ).toBeInTheDocument();
    });

    it('shows the unit price of an entry line, per the unit it was bought in', async () => {
        pageProps = {
            transaction: transaction('ENTRY', { unit_price: '6.0000', expiry_date: '2027-01-31' }),
            stores: [{ id: 1, name: 'Main' }],
        };

        render(<TransactionEdit />);

        expect(screen.getByLabelText(/Unit Price \(OMR per Box\)/)).toHaveValue(6);
        expect(screen.getByLabelText(/Line Total/)).toHaveValue('12.000');
        expect(screen.getByDisplayValue('LOT-7')).toBeInTheDocument();
        expect(screen.getByDisplayValue('Acme')).toBeInTheDocument();
        await waitFor(() => expect(screen.getByDisplayValue('Fridge 1')).toBeInTheDocument());
    });

    it('shows the unit price an approved export line was charged at', async () => {
        // 2 boxes of 100 taken out for 12 OMR: 6 a box.
        pageProps = {
            transaction: transaction('EXPORT', {
                quantity_base_units: '200.000000',
                total_price: '12.0000',
            }),
            stores: [{ id: 1, name: 'Main' }],
        };

        render(<TransactionEdit />);

        expect(screen.getByLabelText(/Unit Price \(OMR per Box\)/)).toHaveValue('6.000');
        expect(screen.getByLabelText(/Line Total/)).toHaveValue('12.000');
        await waitFor(() => expect(axios.get).toHaveBeenCalled());
    });
});
