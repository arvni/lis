import { describe, it, expect, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import AcceptancesTable from '@/Pages/Project/Components/AcceptancesTable';

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
}));

const row = (id, overrides = {}) => ({
    id,
    patient_name: `Patient ${id}`,
    status: 'processing',
    tests: ['Vitamin D'],
    amount: 10.5,
    invoice_id: null,
    invoice_no: null,
    invoice_locked: false,
    ...overrides,
});

const acceptances = [
    row(1),
    row(2),
    row(3, { invoice_id: 9, invoice_no: 'INV-9' }),
    row(4, { status: 'Canceled' }),
    row(5, { status: 'pending' }),
    row(6, { invoice_id: 8, invoice_no: 'INV-8', invoice_locked: true }),
];
const invoices = [
    { id: 9, invoice_no: 'INV-9', status: 'Waiting', locked: false },
    { id: 8, invoice_no: 'INV-8', status: 'Paid', locked: true },
];

const renderTable = (props = {}) => {
    const handlers = {
        onGenerate: vi.fn(),
        onAddToInvoice: vi.fn(),
        onTakeOffInvoice: vi.fn(),
        onRemove: vi.fn(),
    };
    render(
        <AcceptancesTable
            acceptances={acceptances}
            invoices={invoices}
            isOpen
            canViewFinancials
            canGenerateInvoice
            {...handlers}
            {...props}
        />,
    );
    return handlers;
};

describe('Project/AcceptancesTable', () => {
    it('starts with nothing selected and offers only what can be invoiced', () => {
        renderTable();
        expect(screen.queryByRole('button', { name: 'Generate invoice' })).toBeNull();
        [3, 4, 5, 6].forEach((id) =>
            expect(screen.getByLabelText(`Select acceptance ${id}`)).toBeDisabled(),
        );
        expect(screen.getByLabelText('Select acceptance 1')).not.toBeChecked();
    });

    it('generates an invoice for exactly the selected acceptances and shows their total', async () => {
        const { onGenerate } = renderTable();
        await userEvent.click(screen.getByRole('button', { name: 'Select all available (2)' }));
        expect(screen.getByText('2 selected · OMR 21.000')).toBeInTheDocument();

        await userEvent.click(screen.getByLabelText('Select acceptance 2'));
        await userEvent.click(screen.getByRole('button', { name: 'Generate invoice' }));
        expect(onGenerate.mock.calls[0][0].map((a) => a.id)).toEqual([1]);
    });

    it('has no selection for people who cannot invoice, or once the project is closed', () => {
        renderTable({ canGenerateInvoice: false });
        expect(screen.queryByLabelText('Select acceptance 1')).toBeNull();
    });

    it('hides amounts without financial access', () => {
        renderTable({ canViewFinancials: false });
        expect(screen.queryByText('10.500')).toBeNull();
    });

    it('never lets an acceptance leave a locked invoice', () => {
        renderTable({ canEdit: true, canEditInvoice: true, canEditInvoiced: true });
        expect(screen.getByLabelText('Take acceptance 3 off its invoice')).toBeInTheDocument();
        expect(screen.queryByLabelText('Take acceptance 6 off its invoice')).toBeNull();
        expect(screen.queryByLabelText('Remove acceptance 6 from the project')).toBeNull();
    });
});
