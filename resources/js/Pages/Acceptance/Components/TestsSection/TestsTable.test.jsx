import { describe, it, expect } from 'vitest';
import { render, screen, fireEvent, within } from '@testing-library/react';
import TestsTable from './TestsTable.jsx';

/**
 * An item's details used to take a whole column, mostly filled with "No details
 * available". They now sit in a collapsible row under the item, behind a toggle
 * that only items with details get.
 */

const test = (id, details = '') => ({
    id,
    acceptance_id: 1,
    method_test: {
        test: { name: `Test ${id}`, code: `T${id}`, fullName: `Test ${id}`, type: 'TEST' },
        method: { name: `Method ${id}` },
    },
    details,
    price: 10,
    discount: 0,
    patients: [],
    samples: [],
});

const panel = (details) => ({
    id: 'p1',
    panel: { name: 'Panel', code: 'P1', fullName: 'Panel', type: 'PANEL' },
    price: 20,
    discount: 0,
    acceptanceItems: [
        { ...test(10, details), panel_id: 'p1' },
        { ...test(11), panel_id: 'p1' },
    ],
});

describe('TestsTable — item details', () => {
    it('has no Details column', () => {
        render(<TestsTable tests={[test(1, 'Fasting')]} panels={[]} />);
        expect(screen.queryByRole('columnheader', { name: 'Details' })).toBeNull();
    });

    it('opens the details row of a test with details', () => {
        render(<TestsTable tests={[test(1, 'Patient fasting')]} panels={[]} />);
        expect(screen.queryByText('Patient fasting')).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: 'Show details' }));

        expect(screen.getByText('Patient fasting')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Hide details' })).toBeTruthy();
    });

    it('gives no toggle to an item without details', () => {
        render(<TestsTable tests={[test(1)]} panels={[]} />);
        expect(screen.queryByRole('button', { name: 'Show details' })).toBeNull();
    });

    it('opens the details of a test inside a panel', () => {
        render(<TestsTable tests={[]} panels={[panel('Embryo 3')]} />);
        const toggles = screen.getAllByRole('button', { name: 'Show details' });
        expect(toggles).toHaveLength(1);

        fireEvent.click(toggles[0]);

        const table = screen.getByRole('table');
        expect(within(table).getByText('Embryo 3')).toBeTruthy();
    });
});
