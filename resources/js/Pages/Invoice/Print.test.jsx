import { describe, it, expect, vi } from 'vitest';
import { render } from '@testing-library/react';
import Print from '@/Pages/Invoice/Print';

vi.mock('@inertiajs/react', () => ({ Head: () => null }));

const projectInvoice = {
    id: 1,
    invoiceNo: 'INV-1',
    created_at: '2026-12-20T08:00:00Z',
    status: 'Partially Paid',
    owner_type: 'project',
    owner: {
        name: 'Staff Screening',
        reference_no: 'PO-77',
        billingInfo: { name: 'Clinic A Billing', vatIn: 'OM1' },
    },
    subject: { title: 'Staff Screening', lines: [] },
    patients_count: 3,
    out_patient: false,
    acceptance_items: [
        {
            id: 1,
            code: 'VD',
            title: 'Vitamin D',
            qty: 3,
            unit_price: 10.25,
            price: 30.75,
            discount: 0.5,
        },
    ],
    acceptance_items_sum_price: 30.75,
    acceptance_items_sum_discount: 0.5,
    patient_payments: [],
    patient_payments_sum_price: null,
    sponsor_payments_sum_price: 10,
};

describe('Invoice/Print for a project', () => {
    it('prints the project, the merged quantity and exact totals', () => {
        const { container } = render(<Print invoice={projectInvoice} />);
        const text = container.textContent;

        expect(text).toContain('Staff Screening');
        expect(text).toContain('Reference No.: PO-77');
        expect(text).toContain('Number of Patients: 3');
        expect(text).toContain('Client: Clinic A Billing');
        expect(text).toContain('10.250');
        expect(text).toContain('Total (OMR): 30.250');
        expect(text).toContain('Paid (OMR): 10.000');
        expect(text).toContain('Balance (OMR): 20.250');
        expect(text).not.toContain('Patient: ');
        expect(text).not.toContain('Total Patient Amount');
    });
});
