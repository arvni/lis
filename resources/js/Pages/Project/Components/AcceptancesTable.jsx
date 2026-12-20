import { useMemo, useState } from 'react';
import {
    Box,
    Button,
    Checkbox,
    Chip,
    IconButton,
    Link as MuiLink,
    MenuItem,
    Paper,
    Stack,
    Table,
    TableBody,
    TableCell,
    TableContainer,
    TableHead,
    TableRow,
    TextField,
    Tooltip,
    Typography,
} from '@mui/material';
import { PlaylistRemove, ReceiptLong, RemoveCircleOutlined } from '@mui/icons-material';
import { Link } from '@inertiajs/react';
import PropTypes from 'prop-types';
import { canBeInvoiced, formatDay, formatMoney } from '../constants';

/** The project's acceptances, and the selection finance makes an invoice from. */
const AcceptancesTable = ({
    acceptances,
    invoices,
    isOpen,
    processing = false,
    canViewFinancials = false,
    canEdit = false,
    canGenerateInvoice = false,
    canEditInvoice = false,
    canEditInvoiced = false,
    onGenerate,
    onAddToInvoice,
    onTakeOffInvoice,
    onRemove,
}) => {
    const [invoiceFilter, setInvoiceFilter] = useState('all');
    const [picked, setPicked] = useState([]);
    const [targetInvoice, setTargetInvoice] = useState('');

    const canSelect = isOpen && (canGenerateInvoice || canEditInvoice);
    const available = useMemo(
        () => (canSelect ? acceptances.filter(canBeInvoiced) : []),
        [acceptances, canSelect],
    );
    // What was picked and can still be invoiced: rows just invoiced drop out by themselves.
    const selected = available.filter((a) => picked.includes(a.id));
    const selectedIds = selected.map((a) => a.id);
    const selectedTotal = selected.reduce((sum, a) => sum + Number(a.amount ?? 0), 0);
    const allSelected = available.length > 0 && selected.length === available.length;

    const openInvoices = invoices.filter((invoice) => !invoice.locked);
    const target = openInvoices.some((i) => i.id === targetInvoice) ? targetInvoice : '';

    const shown = acceptances.filter((a) => {
        if (invoiceFilter === 'all') return true;
        if (invoiceFilter === 'none') return !a.invoice_id;
        return a.invoice_id === invoiceFilter;
    });

    const toggle = (id) =>
        setPicked((prev) => (prev.includes(id) ? prev.filter((i) => i !== id) : [...prev, id]));

    return (
        <Paper sx={{ mb: 3 }}>
            <Stack
                direction="row"
                spacing={2}
                useFlexGap
                sx={{ p: 2, flexWrap: 'wrap', alignItems: 'center' }}
            >
                <Typography variant="h6" sx={{ flexGrow: 1 }}>
                    Acceptances ({acceptances.length})
                </Typography>
                <TextField
                    select
                    size="small"
                    label="Invoice"
                    value={invoiceFilter}
                    onChange={(e) => setInvoiceFilter(e.target.value)}
                    sx={{ minWidth: 180 }}
                >
                    <MenuItem value="all">All</MenuItem>
                    <MenuItem value="none">Not invoiced</MenuItem>
                    {invoices
                        .filter((invoice) => invoice.status !== 'Canceled')
                        .map((invoice) => (
                            <MenuItem key={invoice.id} value={invoice.id}>
                                {invoice.invoice_no}
                            </MenuItem>
                        ))}
                </TextField>
                {canSelect && (
                    <Button
                        onClick={() => setPicked(allSelected ? [] : available.map((a) => a.id))}
                        disabled={available.length === 0}
                    >
                        {allSelected
                            ? 'Clear selection'
                            : `Select all available (${available.length})`}
                    </Button>
                )}
            </Stack>

            {canSelect && selected.length > 0 && (
                <Stack
                    direction="row"
                    spacing={2}
                    useFlexGap
                    sx={{
                        px: 2,
                        py: 1.5,
                        flexWrap: 'wrap',
                        alignItems: 'center',
                        bgcolor: 'action.selected',
                    }}
                >
                    <Typography sx={{ flexGrow: 1, fontWeight: 600 }}>
                        {selected.length} selected
                        {canViewFinancials && ` · OMR ${formatMoney(selectedTotal)}`}
                    </Typography>
                    {canEditInvoice && openInvoices.length > 0 && (
                        <>
                            <TextField
                                select
                                size="small"
                                label="Existing invoice"
                                value={target}
                                onChange={(e) => setTargetInvoice(e.target.value)}
                                sx={{ minWidth: 170 }}
                            >
                                {openInvoices.map((invoice) => (
                                    <MenuItem key={invoice.id} value={invoice.id}>
                                        {invoice.invoice_no}
                                    </MenuItem>
                                ))}
                            </TextField>
                            <Button
                                variant="outlined"
                                disabled={!target || processing}
                                onClick={() => onAddToInvoice(target, selectedIds)}
                            >
                                Add to it
                            </Button>
                        </>
                    )}
                    {canGenerateInvoice && (
                        <Button
                            variant="contained"
                            startIcon={<ReceiptLong />}
                            disabled={processing}
                            onClick={() => onGenerate(selected)}
                        >
                            Generate invoice
                        </Button>
                    )}
                </Stack>
            )}

            <TableContainer>
                <Table size="small">
                    <TableHead>
                        <TableRow>
                            {canSelect && <TableCell padding="checkbox" />}
                            <TableCell>Acceptance</TableCell>
                            <TableCell>Patient</TableCell>
                            <TableCell>Tests</TableCell>
                            <TableCell>Date</TableCell>
                            <TableCell>Status</TableCell>
                            {canViewFinancials && <TableCell align="right">Amount (OMR)</TableCell>}
                            <TableCell>Invoice</TableCell>
                            <TableCell align="right">Actions</TableCell>
                        </TableRow>
                    </TableHead>
                    <TableBody>
                        {shown.map((row) => {
                            const changeable =
                                !row.invoice_id || (!row.invoice_locked && canEditInvoiced);

                            return (
                                <TableRow
                                    key={row.id}
                                    hover
                                    sx={{ opacity: row.status === 'Canceled' ? 0.55 : 1 }}
                                >
                                    {canSelect && (
                                        <TableCell padding="checkbox">
                                            <Checkbox
                                                checked={selectedIds.includes(row.id)}
                                                disabled={!canBeInvoiced(row)}
                                                onChange={() => toggle(row.id)}
                                                slotProps={{
                                                    input: {
                                                        'aria-label': `Select acceptance ${row.id}`,
                                                    },
                                                }}
                                            />
                                        </TableCell>
                                    )}
                                    <TableCell>
                                        <MuiLink
                                            component={Link}
                                            href={route('acceptances.show', row.id)}
                                        >
                                            #{row.id}
                                        </MuiLink>
                                    </TableCell>
                                    <TableCell>
                                        {row.patient_name}
                                        <Typography
                                            variant="caption"
                                            color="text.secondary"
                                            component="div"
                                        >
                                            {row.reference_code || row.patient_id_no}
                                        </Typography>
                                    </TableCell>
                                    <TableCell sx={{ maxWidth: 260 }}>
                                        {row.tests.join(', ') || '—'}
                                    </TableCell>
                                    <TableCell>{formatDay(row.created_at)}</TableCell>
                                    <TableCell>
                                        <Chip label={row.status} size="small" variant="outlined" />
                                    </TableCell>
                                    {canViewFinancials && (
                                        <TableCell align="right">
                                            {formatMoney(row.amount)}
                                        </TableCell>
                                    )}
                                    <TableCell>{row.invoice_no ?? 'Not invoiced'}</TableCell>
                                    <TableCell align="right">
                                        <Box sx={{ whiteSpace: 'nowrap' }}>
                                            {isOpen &&
                                                row.invoice_id &&
                                                changeable &&
                                                canEditInvoice && (
                                                    <Tooltip title="Take off the invoice">
                                                        <IconButton
                                                            size="small"
                                                            disabled={processing}
                                                            aria-label={`Take acceptance ${row.id} off its invoice`}
                                                            onClick={() => onTakeOffInvoice(row)}
                                                        >
                                                            <PlaylistRemove />
                                                        </IconButton>
                                                    </Tooltip>
                                                )}
                                            {isOpen && changeable && canEdit && (
                                                <Tooltip title="Remove from the project">
                                                    <IconButton
                                                        size="small"
                                                        color="error"
                                                        disabled={processing}
                                                        aria-label={`Remove acceptance ${row.id} from the project`}
                                                        onClick={() => onRemove(row)}
                                                    >
                                                        <RemoveCircleOutlined />
                                                    </IconButton>
                                                </Tooltip>
                                            )}
                                        </Box>
                                    </TableCell>
                                </TableRow>
                            );
                        })}
                        {shown.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={9}
                                    align="center"
                                    sx={{ py: 4, color: 'text.secondary' }}
                                >
                                    {acceptances.length === 0
                                        ? 'No acceptances in this project yet.'
                                        : 'No acceptances match this filter.'}
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </TableContainer>
        </Paper>
    );
};

AcceptancesTable.propTypes = {
    acceptances: PropTypes.array.isRequired,
    invoices: PropTypes.array.isRequired,
    isOpen: PropTypes.bool.isRequired,
    processing: PropTypes.bool,
    canViewFinancials: PropTypes.bool,
    canEdit: PropTypes.bool,
    canGenerateInvoice: PropTypes.bool,
    canEditInvoice: PropTypes.bool,
    canEditInvoiced: PropTypes.bool,
    onGenerate: PropTypes.func.isRequired,
    onAddToInvoice: PropTypes.func.isRequired,
    onTakeOffInvoice: PropTypes.func.isRequired,
    onRemove: PropTypes.func.isRequired,
};

export default AcceptancesTable;
