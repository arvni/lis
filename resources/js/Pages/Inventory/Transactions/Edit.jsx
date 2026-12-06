import { useState } from 'react';
import { Head, router, usePage, useForm } from '@inertiajs/react';
import { Alert, Box, Button, CircularProgress, TextField } from '@mui/material';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import PageHeader from '@/Components/PageHeader';
import { lineFromExisting, toPayloadLine } from './Add/helpers';
import TransactionDetailsCard from './Edit/TransactionDetailsCard';
import LineItemsSection from './Add/LineItemsSection';
import useLineItems from './Add/useLineItems';

const TransactionEdit = () => {
    const { transaction, stores, success, status } = usePage().props;
    const existingLines = (transaction.lines ?? []).map(lineFromExisting);

    const { data, setData, put, processing, errors } = useForm({
        transaction_date: transaction.transaction_date ?? '',
        store_id: transaction.store_id ?? '',
        destination_store_id: transaction.destination_store_id ?? '',
        supplier_id: transaction.supplier_id ?? '',
        invoice_number: transaction.invoice_number ?? '',
        notes: transaction.notes ?? '',
        edit_reason: '',
        lines: existingLines.map(toPayloadLine),
    });

    const [supplierObj, setSupplierObj] = useState(transaction.supplier ?? null);

    const txType = transaction.transaction_type;
    const isEntry = ['ENTRY', 'RETURN'].includes(txType);
    const isTransfer = txType === 'TRANSFER';
    const isApproved = transaction.status === 'APPROVED';

    const lines = useLineItems({ initialLines: existingLines, setData, isEntry });

    const handleSubmit = (e) => {
        e.preventDefault();
        put(route('inventory.transactions.update', transaction.id));
    };

    return (
        <>
            <Head title={`Edit Transaction: ${transaction.reference_number}`} />
            <PageHeader title={`Edit Transaction: ${transaction.reference_number}`} />

            {status && (
                <Alert
                    severity={success ? 'success' : 'error'}
                    sx={{ mb: 2, whiteSpace: 'pre-line' }}
                >
                    {status}
                </Alert>
            )}

            {isApproved && (
                <Alert severity="warning" sx={{ mb: 2 }}>
                    This transaction is <strong>approved</strong> and its stock is already booked.
                    Changing a quantity, item, lot or expiry moves stock by exactly that change;
                    prices, notes and labels never move stock. A change that would take stock that
                    has already been used below zero is refused.
                </Alert>
            )}

            <Box component="form" onSubmit={handleSubmit}>
                <TransactionDetailsCard
                    lockStores={isApproved}
                    txType={txType}
                    data={data}
                    setData={setData}
                    errors={errors}
                    stores={stores}
                    isEntry={isEntry}
                    isTransfer={isTransfer}
                    supplierObj={supplierObj}
                    setSupplierObj={setSupplierObj}
                />

                <LineItemsSection
                    lines={lines}
                    errors={errors}
                    storeId={data.store_id}
                    transactionType={txType}
                />

                {isApproved && (
                    <TextField
                        fullWidth
                        required
                        multiline
                        rows={2}
                        sx={{ mb: 3 }}
                        label="Reason for changing an approved transaction"
                        value={data.edit_reason}
                        onChange={(e) => setData('edit_reason', e.target.value)}
                        error={!!errors.edit_reason}
                        helperText={errors.edit_reason ?? 'Recorded on the audit trail.'}
                    />
                )}

                <Box sx={{ display: 'flex', gap: 2 }}>
                    <Button
                        onClick={() =>
                            router.visit(route('inventory.transactions.show', transaction.id))
                        }
                        variant="outlined"
                    >
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        variant="contained"
                        color="primary"
                        disabled={
                            processing ||
                            lines.lineItems.length === 0 ||
                            (isApproved && !data.edit_reason.trim())
                        }
                        startIcon={processing && <CircularProgress size={16} />}
                    >
                        Save Changes
                    </Button>
                </Box>
            </Box>
        </>
    );
};

const breadcrumbs = (tx) => [
    { title: 'Inventory', link: null },
    { title: 'Transactions', link: route('inventory.transactions.index') },
    {
        title: tx?.reference_number || 'Transaction',
        link: route('inventory.transactions.show', tx?.id),
    },
    { title: 'Edit', link: null },
];

TransactionEdit.layout = (page) => (
    <AuthenticatedLayout auth={page.props.auth} breadcrumbs={breadcrumbs(page.props.transaction)}>
        {page}
    </AuthenticatedLayout>
);

export default TransactionEdit;
