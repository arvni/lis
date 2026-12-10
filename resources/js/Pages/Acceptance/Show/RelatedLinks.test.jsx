import { describe, it, expect, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import QuickActions from '@/Pages/Acceptance/Show/QuickActions';
import SamplesSection from '@/Pages/Acceptance/Show/SamplesSection';

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
}));

const acceptance = { id: 5 };

describe('Acceptance/Show related links', () => {
    it('shows the invoice and referrer order buttons only when the server offers them', () => {
        const { rerender } = render(<QuickActions acceptance={acceptance} />);
        expect(screen.queryByText('Invoice')).toBeNull();
        expect(screen.queryByText('Referrer Order')).toBeNull();

        rerender(
            <QuickActions
                acceptance={acceptance}
                invoiceId={7}
                referrerOrders={[{ id: 3, order_id: 'ORD-1', status: 'processing' }]}
            />,
        );
        expect(screen.getByText('Invoice')).toBeTruthy();
        expect(screen.getByText('Referrer Order')).toBeTruthy();
    });

    it('names each order when there are several', () => {
        render(
            <QuickActions
                acceptance={acceptance}
                referrerOrders={[
                    { id: 3, order_id: 'ORD-1' },
                    { id: 4, order_id: 'ORD-2' },
                ]}
            />,
        );
        expect(screen.getByText('Referrer Order ORD-1')).toBeTruthy();
        expect(screen.getByText('Referrer Order ORD-2')).toBeTruthy();
    });

    it('lists samples, linking barcodes only for users who may list samples', () => {
        const samples = [{ id: 1, barcode: 'BC-1', sample_type: 'Blood', status: 'received' }];
        const { rerender } = render(
            <SamplesSection acceptanceId={5} samples={samples} expanded onChange={() => {}} />,
        );
        expect(screen.getByText('BC-1').closest('a')).toBeNull();
        expect(screen.queryByText('Open in Samples')).toBeNull();

        rerender(
            <SamplesSection
                acceptanceId={5}
                samples={samples}
                canListSamples
                expanded
                onChange={() => {}}
            />,
        );
        expect(screen.getByText('BC-1').closest('a')).not.toBeNull();
        expect(screen.getByText('Open in Samples')).toBeTruthy();
    });

    it('says when nothing is collected yet', () => {
        render(<SamplesSection acceptanceId={5} expanded onChange={() => {}} />);
        expect(screen.getByText('No samples collected yet.')).toBeTruthy();
    });
});
