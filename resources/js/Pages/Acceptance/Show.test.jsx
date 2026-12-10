import { describe, it, expect, vi, beforeEach } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';
import { router } from '@inertiajs/react';
import { useSnackbar } from 'notistack';
import Show from '@/Pages/Acceptance/Show';
import TestItemsSection from '@/Pages/Acceptance/Show/TestItemsSection';
import Payment from '@/Pages/Acceptance/Components/Payment';
import PageHeader from '@/Components/PageHeader.jsx';

vi.mock('@inertiajs/react', () => ({
    router: { put: vi.fn(), post: vi.fn() },
    Head: () => null,
}));

vi.mock('notistack', () => ({ useSnackbar: vi.fn() }));

// Capture the handlers the section receives; the rest of the page is noise here.
vi.mock('@/Pages/Acceptance/Show/TestItemsSection', () => ({ default: vi.fn(() => null) }));
vi.mock('@/Layouts/AuthenticatedLayout', () => ({ default: () => null }));
vi.mock('@/Pages/Patient/Components/PatientInfo', () => ({ default: () => null }));
vi.mock('@/Pages/Acceptance/Components/Prescription', () => ({ default: () => null }));
vi.mock('@/Pages/Acceptance/Components/Payment', () => ({ default: vi.fn(() => null) }));
// Render only the header's actions, so its buttons can be clicked.
vi.mock('@/Components/PageHeader.jsx', () => ({
    default: vi.fn(({ actions }) => <div>{actions}</div>),
}));
vi.mock('@/Components/InlineTagManager', () => ({ default: () => null }));
vi.mock('@/Pages/Acceptance/Show/StatusChip', () => ({ default: () => null }));
vi.mock('@/Pages/Acceptance/Show/PriorityChanger', () => ({ default: () => null }));
vi.mock('@/Pages/Acceptance/Show/SummaryCards', () => ({ default: () => null }));
vi.mock('@/Pages/Acceptance/Show/QuickActions', () => ({ default: () => null }));
vi.mock('@/Pages/Acceptance/Show/ReportSamplingSection', () => ({ default: () => null }));
vi.mock('@/Pages/Acceptance/Show/DoctorInfoSection', () => ({ default: () => null }));

const acceptance = {
    id: 5,
    status: 'pending',
    created_at: '2026-01-01T00:00:00Z',
    acceptance_items: { tests: [], panels: [] },
    howReport: {},
};

const panel = { acceptanceItems: [{ id: 42 }] };

let enqueueSnackbar;

const renderShow = (props = {}) => {
    render(
        <Show
            acceptance={acceptance}
            patient={{ id: 1 }}
            acceptanceItems={[]}
            invoice={null}
            canEdit
            status={null}
            {...props}
        />,
    );

    return TestItemsSection.mock.calls[0][0];
};

beforeEach(() => {
    vi.clearAllMocks();
    enqueueSnackbar = vi.fn();
    vi.mocked(useSnackbar).mockReturnValue({ enqueueSnackbar });
});

describe('Acceptance/Show financial visibility', () => {
    it('leaves out the payment section when the user cannot see financials', () => {
        renderShow();

        expect(Payment).not.toHaveBeenCalled();
    });

    it('renders the payment section once the user can see financials', () => {
        renderShow({ canViewFinancials: true });

        expect(Payment).toHaveBeenCalled();
    });

    it('tells the items section whether to show prices', () => {
        expect(renderShow().canViewFinancials).toBe(false);

        vi.clearAllMocks();

        expect(renderShow({ canViewFinancials: true }).canViewFinancials).toBe(true);
    });
});

describe('Acceptance/Show eject panel', () => {
    it('sends an empty body so the options are not read as request data', () => {
        renderShow().onEjectPanel(panel);

        const [, data, options] = vi.mocked(router.put).mock.calls[0];
        expect(data).toEqual({});
        expect(options.only).toEqual(['acceptance']);
    });

    // Eject has no dialog, so a rejected request used to vanish entirely.
    it('surfaces a rejected eject in the snackbar', () => {
        renderShow().onEjectPanel(panel);

        const { onError } = vi.mocked(router.put).mock.calls[0][2];
        onError({ message: 'This acceptance item is not part of a panel.' });

        expect(enqueueSnackbar).toHaveBeenCalledWith(
            'This acceptance item is not part of a panel.',
            { variant: 'error' },
        );
    });

    it('reports every error when the response carries more than one', () => {
        renderShow().onEjectPanel(panel);

        const { onError } = vi.mocked(router.put).mock.calls[0][2];
        onError({ message: 'first problem', other: ['second problem'] });

        expect(enqueueSnackbar).toHaveBeenCalledTimes(2);
        expect(enqueueSnackbar).toHaveBeenCalledWith('second problem', { variant: 'error' });
    });

    it('does nothing when the panel has no items to eject', () => {
        renderShow().onEjectPanel({ acceptanceItems: [] });

        expect(router.put).not.toHaveBeenCalled();
    });
});

describe('Acceptance/Show sync with provider', () => {
    it('is hidden unless the acceptance can be synced', () => {
        renderShow();

        expect(screen.queryByText('Sync with Provider')).toBeNull();
        expect(PageHeader).toHaveBeenCalled();
    });

    it('posts to the sync endpoint and reports why nothing was sent', () => {
        renderShow({ canSyncWithProvider: true });

        fireEvent.click(screen.getByText('Sync with Provider'));

        const [url, data, options] = vi.mocked(router.post).mock.calls[0];
        expect(url).toBe('/acceptances.syncWithProvider/5');
        expect(data).toEqual({});
        options.onError({ sync: 'Nothing on this acceptance is ready to send yet.' });
        expect(enqueueSnackbar).toHaveBeenCalledWith(
            'Nothing on this acceptance is ready to send yet.',
            { variant: 'error' },
        );
    });
});

describe('Acceptance/Show resend report SMS', () => {
    it('is hidden unless the report message can be resent', () => {
        renderShow();

        expect(screen.queryByText('Resend Report SMS')).toBeNull();
    });

    it('posts to the resend endpoint and reports why nothing was sent', () => {
        renderShow({ canResendReportMessage: true });

        fireEvent.click(screen.getByText('Resend Report SMS'));

        const [url, data, options] = vi.mocked(router.post).mock.calls[0];
        expect(url).toBe('/acceptances.resendReportMessage/5');
        expect(data).toEqual({});
        options.onError({ resend: 'The patient has no phone number.' });
        expect(enqueueSnackbar).toHaveBeenCalledWith('The patient has no phone number.', {
            variant: 'error',
        });
    });
});
