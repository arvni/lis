import { describe, it, expect, vi, beforeEach } from 'vitest';
import { fireEvent, render, screen, within } from '@testing-library/react';
import { router, usePage } from '@inertiajs/react';
import SamplesIndex from '@/Pages/QC/Samples/Index';

vi.mock('@inertiajs/react', () => ({
    router: { get: vi.fn(), post: vi.fn() },
    usePage: vi.fn(),
    Head: () => null,
}));
vi.mock('@/Layouts/AuthenticatedLayout', () => ({ default: ({ children }) => children }));
vi.mock('@/Components/PageHeader.jsx', () => ({ default: () => null }));

const samples = { data: [], total: 0, last_page: 1, current_page: 1 };

const renderPage = (props) => {
    vi.mocked(usePage).mockReturnValue({ props: { samples, ...props } });
    render(<SamplesIndex />);
};

beforeEach(() => vi.clearAllMocks());

describe('QC/Samples section filter', () => {
    it('is hidden when the user has no sections', () => {
        renderPage({ sections: [] });

        expect(screen.queryByLabelText('Section')).toBeNull();
    });

    it('filters by the chosen section and clears with "All my sections"', () => {
        renderPage({ sections: [{ id: 3, name: 'Sample QC-seq' }], filters: {} });

        fireEvent.mouseDown(screen.getByLabelText('Section'));
        fireEvent.click(within(screen.getByRole('listbox')).getByText('Sample QC-seq'));
        expect(router.get).toHaveBeenLastCalledWith(
            '/qc.samples.index',
            { section_id: 3 },
            expect.anything(),
        );
    });

    it('goes back to all sections', () => {
        renderPage({ sections: [{ id: 3, name: 'Sample QC-seq' }], filters: { section_id: 3 } });

        fireEvent.mouseDown(screen.getByLabelText('Section'));
        fireEvent.click(within(screen.getByRole('listbox')).getByText('All my sections'));
        expect(router.get).toHaveBeenLastCalledWith('/qc.samples.index', {}, expect.anything());
    });
});

describe('QC/Samples other filters', () => {
    it('searches on Enter, keeping the other filters', () => {
        renderPage({ filters: { section_id: 3 }, sections: [{ id: 3, name: 'Sample QC-seq' }] });

        const search = screen.getByLabelText('Search');
        fireEvent.change(search, { target: { value: ' BC-1 ' } });
        fireEvent.keyDown(search, { key: 'Enter' });

        expect(router.get).toHaveBeenLastCalledWith(
            '/qc.samples.index',
            { section_id: 3, search: 'BC-1' },
            expect.anything(),
        );
    });

    it('filters by sample type and dates, and clears everything', () => {
        renderPage({ sampleTypes: [{ id: 7, name: 'Blood' }], filters: {} });

        fireEvent.mouseDown(screen.getByLabelText('Sample Type'));
        fireEvent.click(within(screen.getByRole('listbox')).getByText('Blood'));
        expect(router.get).toHaveBeenLastCalledWith(
            '/qc.samples.index',
            { sample_type_id: 7 },
            expect.anything(),
        );

        fireEvent.change(screen.getByLabelText('Collected from'), {
            target: { value: '2026-12-01' },
        });
        expect(router.get).toHaveBeenLastCalledWith(
            '/qc.samples.index',
            { collected_from: '2026-12-01' },
            expect.anything(),
        );
    });

    it('offers Clear only when a filter is set', () => {
        renderPage({ filters: {} });
        expect(screen.queryByText('Clear')).toBeNull();
    });

    it('clears all filters', () => {
        renderPage({ filters: { search: 'x', collected_to: '2026-12-09' } });

        fireEvent.click(screen.getByText('Clear'));
        expect(router.get).toHaveBeenLastCalledWith('/qc.samples.index', {}, expect.anything());
    });
});
