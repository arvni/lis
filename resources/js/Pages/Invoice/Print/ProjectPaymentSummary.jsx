import { Table, TableCell, TableRow } from '@mui/material';

const money = (value) => Number(value || 0).toFixed(3);

// A project's invoice has one payer, the referrer: what it comes to, what is paid, what is left
const ProjectPaymentSummary = ({ invoice }) => {
    const total =
        Number(invoice.acceptance_items_sum_price || 0) -
        Number(invoice.acceptance_items_sum_discount || 0);
    const paid =
        Number(invoice.patient_payments_sum_price || 0) +
        Number(invoice.sponsor_payments_sum_price || 0);

    return (
        <TableRow>
            <TableCell sx={{ padding: 0 }}>
                <Table sx={{ '& td': { border: '2px solid', fontWeight: 'bolder' } }}>
                    <TableRow>
                        <TableCell>Total (OMR): {money(total)}</TableCell>
                        <TableCell>Paid (OMR): {money(paid)}</TableCell>
                        <TableCell>Balance (OMR): {money(total - paid)}</TableCell>
                    </TableRow>
                </Table>
            </TableCell>
        </TableRow>
    );
};

export default ProjectPaymentSummary;
