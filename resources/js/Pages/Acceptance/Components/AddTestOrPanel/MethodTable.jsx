import {
    Box,
    Typography,
    Paper,
    Chip,
    Alert,
    Table,
    TableHead,
    TableBody,
    TableRow,
    TableCell,
    TableContainer,
    Tooltip,
} from '@mui/material';
import { AccessTime, Paid } from '@mui/icons-material';
import { sameWorkflow } from './workflowLock';

// ─── Method Selection Table ────────────────────────────────────────────────────
const MethodTable = ({ methodTests = [], selectedId, onSelect, workflowLock = null }) => {
    if (!methodTests.length)
        return <Alert severity="info">No methods available for this test.</Alert>;

    const isBlocked = (method) => Boolean(workflowLock) && !sameWorkflow(method, workflowLock);
    const activeMethodTests = methodTests.filter((m) => m?.status);
    const noneAllowed = workflowLock && activeMethodTests.every(({ method }) => isBlocked(method));

    return (
        <>
            {workflowLock && (
                <Alert severity={noneAllowed ? 'warning' : 'info'} sx={{ mb: 1 }}>
                    {noneAllowed
                        ? 'This item is already under way and none of these methods use its workflow. Pick another test.'
                        : 'This item is already under way: only methods that use the same workflow can be selected.'}
                </Alert>
            )}
            <TableContainer component={Paper} variant="outlined" sx={{ borderRadius: 1.5 }}>
                <Table size="small">
                    <TableHead sx={{ bgcolor: 'grey.50' }}>
                        <TableRow>
                            <TableCell>Method</TableCell>
                            <TableCell align="center">
                                <Box
                                    sx={{
                                        display: 'flex',
                                        alignItems: 'center',
                                        justifyContent: 'center',
                                        gap: 0.5,
                                    }}
                                >
                                    <AccessTime fontSize="inherit" /> TAT
                                </Box>
                            </TableCell>
                            <TableCell align="right">
                                <Box
                                    sx={{
                                        display: 'flex',
                                        alignItems: 'center',
                                        justifyContent: 'flex-end',
                                        gap: 0.5,
                                    }}
                                >
                                    <Paid fontSize="inherit" /> Price
                                </Box>
                            </TableCell>
                        </TableRow>
                    </TableHead>
                    <TableBody>
                        {activeMethodTests.map(({ id, method }) => {
                            const blocked = isBlocked(method);
                            return (
                                <TableRow
                                    key={id}
                                    hover={!blocked}
                                    selected={selectedId === id}
                                    aria-disabled={blocked || undefined}
                                    onClick={blocked ? undefined : () => onSelect(id)}
                                    sx={{
                                        cursor: blocked ? 'not-allowed' : 'pointer',
                                        opacity: blocked ? 0.45 : 1,
                                        '&.Mui-selected': { bgcolor: 'primary.50' },
                                    }}
                                >
                                    <TableCell>
                                        <Tooltip
                                            title={blocked ? 'Uses a different workflow' : ''}
                                            placement="top-start"
                                        >
                                            <Typography
                                                variant="body2"
                                                fontWeight={selectedId === id ? 'bold' : 'normal'}
                                            >
                                                {method?.name}
                                            </Typography>
                                        </Tooltip>
                                    </TableCell>
                                    <TableCell align="center">
                                        {method?.turnaround_time ? (
                                            <Chip
                                                label={`${method.turnaround_time}d`}
                                                size="small"
                                                color={
                                                    method.turnaround_time <= 2
                                                        ? 'success'
                                                        : 'primary'
                                                }
                                            />
                                        ) : (
                                            <Typography variant="caption" color="text.disabled">
                                                —
                                            </Typography>
                                        )}
                                    </TableCell>
                                    <TableCell align="right">
                                        {method?.price_type === 'Fix' ? (
                                            <Typography variant="body2" fontWeight="medium">
                                                {method.price} OMR
                                            </Typography>
                                        ) : (
                                            <Chip
                                                label={method?.price_type}
                                                size="small"
                                                color="warning"
                                            />
                                        )}
                                    </TableCell>
                                </TableRow>
                            );
                        })}
                    </TableBody>
                </Table>
            </TableContainer>
        </>
    );
};

export default MethodTable;
