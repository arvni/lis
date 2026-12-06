import { Card, CardContent, CardHeader, Grid, MenuItem, TextField } from '@mui/material';
import SupplierSelect from '@/Pages/Inventory/Components/SupplierSelect';

const TransactionDetailsCard = ({
    txType,
    data,
    setData,
    errors,
    stores,
    isEntry,
    isTransfer,
    supplierObj,
    setSupplierObj,
    lockStores = false,
}) => (
    <Card sx={{ mb: 3 }}>
        <CardHeader title="Transaction Details" />
        <CardContent>
            <Grid container spacing={2}>
                <Grid size={{ xs: 12, md: 4 }}>
                    <TextField fullWidth disabled label="Transaction Type" value={txType} />
                </Grid>
                <Grid size={{ xs: 12, md: 4 }}>
                    <TextField
                        fullWidth
                        required
                        type="date"
                        label="Transaction Date"
                        value={data.transaction_date}
                        onChange={(e) => setData('transaction_date', e.target.value)}
                        slotProps={{ inputLabel: { shrink: true } }}
                    />
                </Grid>
                <Grid size={{ xs: 12, md: 4 }}>
                    <TextField
                        select
                        fullWidth
                        required
                        label="Source Store"
                        disabled={lockStores}
                        helperText={lockStores ? 'Use a transfer to move booked stock' : undefined}
                        value={data.store_id}
                        onChange={(e) => setData('store_id', e.target.value)}
                        error={!!errors.store_id}
                    >
                        {stores.map((s) => (
                            <MenuItem key={s.id} value={s.id}>
                                {s.name}
                            </MenuItem>
                        ))}
                    </TextField>
                </Grid>
                {isTransfer && (
                    <Grid size={{ xs: 12, md: 4 }}>
                        <TextField
                            select
                            fullWidth
                            required
                            label="Destination Store"
                            disabled={lockStores}
                            value={data.destination_store_id}
                            onChange={(e) => setData('destination_store_id', e.target.value)}
                        >
                            {stores.map((s) => (
                                <MenuItem key={s.id} value={s.id}>
                                    {s.name}
                                </MenuItem>
                            ))}
                        </TextField>
                    </Grid>
                )}
                {isEntry && (
                    <Grid size={{ xs: 12, md: 4 }}>
                        <SupplierSelect
                            label="Supplier (optional)"
                            value={supplierObj}
                            onChange={(s) => {
                                setSupplierObj(s);
                                setData((current) => ({
                                    ...current,
                                    supplier_id: s?.id ?? '',
                                    // An invoice number belongs to the supplier it came from.
                                    invoice_number: s ? current.invoice_number : '',
                                }));
                            }}
                        />
                    </Grid>
                )}
                {isEntry && supplierObj && (
                    <Grid size={{ xs: 12, md: 4 }}>
                        <TextField
                            fullWidth
                            label="Supplier Invoice No (optional)"
                            value={data.invoice_number ?? ''}
                            onChange={(e) => setData('invoice_number', e.target.value)}
                            error={!!errors.invoice_number}
                            helperText={errors.invoice_number}
                            slotProps={{ htmlInput: { maxLength: 100 } }}
                        />
                    </Grid>
                )}
                <Grid size={12}>
                    <TextField
                        fullWidth
                        multiline
                        rows={2}
                        label="Notes"
                        value={data.notes}
                        onChange={(e) => setData('notes', e.target.value)}
                    />
                </Grid>
            </Grid>
        </CardContent>
    </Card>
);

export default TransactionDetailsCard;
