import {
    Button,
    Chip,
    Paper,
    Table,
    TableBody,
    TableCell,
    TableContainer,
    TableHead,
    TableRow,
    Typography,
} from '@mui/material';
import PropTypes from 'prop-types';
import { formatDay, formatMoney, invoiceStatusColor } from '../constants';

const InvoicesTable = ({ invoices, canViewFinancials = false, canViewInvoice = false }) => (
    <Paper sx={{ mb: 3 }}>
        <Typography variant="h6" sx={{ p: 2 }}>
            Invoices ({invoices.length})
        </Typography>
        <TableContainer>
            <Table size="small">
                <TableHead>
                    <TableRow>
                        <TableCell>Invoice</TableCell>
                        <TableCell>Date</TableCell>
                        <TableCell>Status</TableCell>
                        <TableCell align="right">Acceptances</TableCell>
                        {canViewFinancials && (
                            <>
                                <TableCell align="right">Total (OMR)</TableCell>
                                <TableCell align="right">Paid (OMR)</TableCell>
                                <TableCell align="right">Balance (OMR)</TableCell>
                            </>
                        )}
                        <TableCell />
                    </TableRow>
                </TableHead>
                <TableBody>
                    {invoices.map((invoice) => (
                        <TableRow key={invoice.id} hover>
                            <TableCell>{invoice.invoice_no}</TableCell>
                            <TableCell>{formatDay(invoice.created_at)}</TableCell>
                            <TableCell>
                                <Chip
                                    label={invoice.status}
                                    size="small"
                                    color={invoiceStatusColor(invoice.status)}
                                />
                            </TableCell>
                            <TableCell align="right">{invoice.acceptances_count}</TableCell>
                            {canViewFinancials && (
                                <>
                                    <TableCell align="right">
                                        {formatMoney(invoice.total)}
                                    </TableCell>
                                    <TableCell align="right">{formatMoney(invoice.paid)}</TableCell>
                                    <TableCell align="right">
                                        {invoice.status === 'Canceled'
                                            ? '—'
                                            : formatMoney(invoice.total - invoice.paid)}
                                    </TableCell>
                                </>
                            )}
                            <TableCell align="right">
                                {canViewInvoice && (
                                    <Button
                                        size="small"
                                        href={route('invoices.show', invoice.id)}
                                        target="_blank"
                                    >
                                        Print
                                    </Button>
                                )}
                            </TableCell>
                        </TableRow>
                    ))}
                    {invoices.length === 0 && (
                        <TableRow>
                            <TableCell
                                colSpan={8}
                                align="center"
                                sx={{ py: 4, color: 'text.secondary' }}
                            >
                                No invoices yet. Select acceptances above to generate one.
                            </TableCell>
                        </TableRow>
                    )}
                </TableBody>
            </Table>
        </TableContainer>
    </Paper>
);

InvoicesTable.propTypes = {
    invoices: PropTypes.array.isRequired,
    canViewFinancials: PropTypes.bool,
    canViewInvoice: PropTypes.bool,
};

export default InvoicesTable;
