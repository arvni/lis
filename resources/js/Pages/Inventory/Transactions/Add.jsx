import { useState } from 'react';
import { Head, router, usePage, useForm } from '@inertiajs/react';
import { Box, Button, CircularProgress } from '@mui/material';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import PageHeader from '@/Components/PageHeader';
import { linesFromSource, payloadFromSource } from './Add/helpers';
import TransactionDetailsCard from './Add/TransactionDetailsCard';
import LineItemsSection from './Add/LineItemsSection';
import useLineItems from './Add/useLineItems';

const TransactionAdd = () => {
    const { transactionTypes, stores, defaults } = usePage().props;

    const { data, setData, post, processing, errors } = useForm({
        transaction_type: defaults?.transaction_type ?? '',
        transaction_date: new Date().toISOString().split('T')[0],
        store_id: defaults?.store_id ?? '',
        destination_store_id: defaults?.destination_store_id ?? '',
        supplier_id: defaults?.supplier_id ?? '',
        // A repeated transaction is a new delivery, so never its invoice.
        invoice_number: '',
        notes: defaults?.notes ?? '',
        lines: defaults?.lines?.map(payloadFromSource) ?? [],
    });

    const [supplierObj, setSupplierObj] = useState(defaults?.supplier ?? null);
    const isEntry = ['ENTRY', 'RETURN'].includes(data.transaction_type);
    const isTransfer = data.transaction_type === 'TRANSFER';

    const lines = useLineItems({
        initialLines: linesFromSource(defaults?.lines),
        setData,
        isEntry,
    });

    const handleSubmit = (e) => {
        e.preventDefault();
        post(route('inventory.transactions.store'));
    };

    return (
        <>
            <Head title="New Stock Transaction" />
            <PageHeader title="New Stock Transaction" />
            <Box component="form" onSubmit={handleSubmit}>
                <TransactionDetailsCard
                    data={data}
                    setData={setData}
                    errors={errors}
                    transactionTypes={transactionTypes}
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
                    transactionType={data.transaction_type}
                />

                <Box sx={{ display: 'flex', gap: 2 }}>
                    <Button
                        onClick={() => router.visit(route('inventory.transactions.index'))}
                        variant="outlined"
                    >
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        variant="contained"
                        color="success"
                        disabled={processing || lines.lineItems.length === 0}
                        startIcon={processing && <CircularProgress size={16} />}
                    >
                        Save Transaction
                    </Button>
                </Box>
            </Box>
        </>
    );
};

const breadcrumbs = [
    { title: 'Inventory', link: null },
    { title: 'Transactions', link: route('inventory.transactions.index') },
    { title: 'New', link: null },
];

TransactionAdd.layout = (page) => (
    <AuthenticatedLayout auth={page.props.auth} breadcrumbs={breadcrumbs}>
        {page}
    </AuthenticatedLayout>
);

export default TransactionAdd;
