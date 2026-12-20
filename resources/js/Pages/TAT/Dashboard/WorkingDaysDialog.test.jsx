import { describe, it, expect, vi, beforeEach } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';
import { router } from '@inertiajs/react';
import WorkingDaysDialog from './WorkingDaysDialog';
import { WorkingDays } from './widgets';

vi.mock('@inertiajs/react', () => ({
    router: { put: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));

const calendar = {
    weekdays: [0, 1, 2, 3, 4],
    exceptions: [{ id: 5, date: '2026-11-25', is_working: false, title: 'National Day' }],
    can_manage: true,
};

const renderDialog = (props = {}) => {
    const onChanged = vi.fn();
    render(
        <WorkingDaysDialog
            open
            onClose={vi.fn()}
            onChanged={onChanged}
            calendar={{ ...calendar, ...props }}
        />,
    );
    return onChanged;
};

beforeEach(() => vi.clearAllMocks());

describe('WorkingDaysDialog', () => {
    it('saves the working week and reports the change', () => {
        const onChanged = renderDialog();
        fireEvent.click(screen.getByRole('button', { name: 'Sat' }));
        fireEvent.click(screen.getByRole('button', { name: 'Save week' }));

        const [, data, options] = router.put.mock.calls[0];
        expect(data).toEqual({ weekdays: [0, 1, 2, 3, 4, 6] });
        options.onSuccess();
        expect(onChanged).toHaveBeenCalled();
    });

    it('adds a day off', () => {
        renderDialog();
        fireEvent.change(screen.getByLabelText(/Title/), { target: { value: 'Eid' } });
        fireEvent.change(screen.getByLabelText(/From/), { target: { value: '2026-03-19' } });
        fireEvent.click(screen.getByRole('button', { name: 'Add' }));

        expect(router.post.mock.calls[0][1]).toEqual({
            title: 'Eid',
            is_working: '0',
            date_from: '2026-03-19',
            date_to: null,
        });
    });

    it('removes a day', () => {
        renderDialog();
        fireEvent.click(screen.getByRole('button', { name: /Remove National Day/ }));
        expect(router.delete).toHaveBeenCalledTimes(1);
    });

    it('is read-only without permission', () => {
        renderDialog({ can_manage: false });
        expect(screen.getByText('National Day')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Save week' })).toBeNull();
        expect(screen.queryByRole('button', { name: 'Add' })).toBeNull();
        expect(screen.queryByRole('button', { name: /Remove/ })).toBeNull();
    });
});

describe('WorkingDays', () => {
    const row = { max_tat: 5, elapsed_working_days: 3, remaining_working_days: 2 };

    it.each([
        [{}, '2 left'],
        [{ elapsed_working_days: 5, remaining_working_days: 0 }, 'Due today'],
        [{ elapsed_working_days: 8, remaining_working_days: -3, is_breached: true }, '3 overdue'],
    ])('shows what is left %#', (extra, label) => {
        render(<WorkingDays row={{ ...row, ...extra }} />);
        expect(screen.getByText(label)).toBeInTheDocument();
    });
});
