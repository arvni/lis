import {
    Alert,
    Box,
    Button,
    Card,
    CardContent,
    CardHeader,
    Stack,
    Typography,
} from '@mui/material';
import AddIcon from '@mui/icons-material/Add';
import LotPickerDialog from '@/Pages/Inventory/Components/LotPickerDialog';
import { formatMoney } from '@/Pages/Inventory/PurchaseRequests/Print/format';
import { USES_EXISTING_LOTS } from './helpers';
import LineItemCard from './LineItemCard';

const lineTotal = (line) => (Number(line.quantity) || 0) * (Number(line.unit_price) || 0);

/**
 * The "Line Items" card of the Add and Edit transaction pages: one card per
 * line, an Add Line button, and the lot picker for barcodes matching several lots.
 */
const LineItemsSection = ({ lines, errors, storeId, transactionType }) => {
    const isEntry = ['ENTRY', 'RETURN'].includes(transactionType);
    const usesExistingLots = USES_EXISTING_LOTS.includes(transactionType);
    const showFifo = ['EXPORT', 'TRANSFER'].includes(transactionType);
    const { lineItems, lotPickerLine } = lines;
    const total = lineItems.reduce((sum, line) => sum + lineTotal(line), 0);

    return (
        <Card sx={{ mb: 3 }}>
            <CardHeader
                title="Line Items"
                subheader={`${lineItems.length} line${lineItems.length !== 1 ? 's' : ''}`}
                action={
                    isEntry && (
                        <Typography variant="subtitle1" sx={{ pr: 1, pt: 1 }}>
                            Total: <strong>{formatMoney(total)} OMR</strong>
                        </Typography>
                    )
                }
            />
            <CardContent>
                {lineItems.length === 0 ? (
                    <Alert severity="info">
                        Click &quot;Add Line&quot; to add items. You can scan the barcode on each
                        item to auto-fill details.
                    </Alert>
                ) : (
                    <Stack spacing={2}>
                        {lineItems.map((line, idx) => (
                            <LineItemCard
                                key={line.id ?? `new-${idx}`}
                                line={line}
                                idx={idx}
                                errors={errors}
                                storeId={storeId}
                                transactionType={transactionType}
                                isEntry={isEntry}
                                usesExistingLots={usesExistingLots}
                                showExpiry={!usesExistingLots}
                                showFifo={showFifo}
                                onRemove={() => lines.removeLine(idx)}
                                onUnlock={() => lines.unlockLine(idx)}
                                onUpdate={(field, value) => lines.updateLine(idx, field, value)}
                                onSetItem={(item) => lines.setLineItem(idx, item)}
                                onSetUnit={(unit) => lines.setLineUnit(idx, unit)}
                                onSetLot={(lot) => lines.setLineLot(idx, lot)}
                                onSetLocation={(loc) => lines.setLineLocation(idx, loc)}
                                onBarcodeFound={(scanData) =>
                                    lines.handleBarcodeFound(idx, scanData)
                                }
                                onBarcodeNotFound={(bc) => lines.handleBarcodeNotFound(idx, bc)}
                            />
                        ))}
                    </Stack>
                )}
                {errors.lines && (
                    <Alert severity="error" sx={{ mt: 2 }}>
                        {errors.lines}
                    </Alert>
                )}
            </CardContent>
            <Box sx={{ px: 2, pb: 2 }}>
                <Button
                    startIcon={<AddIcon />}
                    size="small"
                    variant="outlined"
                    onClick={lines.addLine}
                >
                    Add Line
                </Button>
            </Box>

            <LotPickerDialog
                open={lotPickerLine !== null}
                lots={
                    lotPickerLine !== null ? (lineItems[lotPickerLine]?._lots_from_scan ?? []) : []
                }
                onSelect={lines.handleLotPicked}
                onClose={() => lines.setLotPickerLine(null)}
            />
        </Card>
    );
};

export default LineItemsSection;
