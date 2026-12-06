import { useState } from 'react';
import { Head, usePage, router } from '@inertiajs/react';
import {
    Box,
    Button,
    Card,
    CardContent,
    Chip,
    FormControlLabel,
    Grid,
    MenuItem,
    Switch,
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableRow,
    TextField,
    Tooltip,
    Typography,
} from '@mui/material';
import VisibilityIcon from '@mui/icons-material/Visibility';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import PageHeader from '@/Components/PageHeader';
import { StockBadge } from '../Components/StockBadge';
import { formatMoney } from '../PurchaseRequests/Print/format';

const DEPARTMENTS = ['LAB', 'ADM', 'MNT', 'CLN', 'IT', 'FAC'];
const MATERIAL_TYPES = ['CHM', 'SLD', 'LQD', 'ELC', 'CSM', 'BIO', 'GLS', 'PPE', 'RGT', 'OTH'];

const StockIndex = () => {
    const { stock, stores, storeId, locations = [], filters = {} } = usePage().props;

    // Cost of the usable stock listed (quantity × the cost each lot was booked in at).
    const totalValue = stock.reduce((sum, row) => sum + Number(row.value ?? 0), 0);
    const unpricedItems = stock.filter((row) => row.unpriced_lots > 0).length;

    const [search, setSearch] = useState(filters.search ?? '');
    const [department, setDepartment] = useState(filters.department ?? '');
    const [materialType, setMaterialType] = useState(filters.material_type ?? '');
    const [locationId, setLocationId] = useState(filters.location_id ?? '');
    const [lowStockOnly, setLowStockOnly] = useState(!!filters.low_stock_only);
    const [expiredOnly, setExpiredOnly] = useState(!!filters.expired_only);

    const applyFilters = (overrides = {}) => {
        const params = {
            store_id: storeId || undefined,
            search: search || undefined,
            department: department || undefined,
            material_type: materialType || undefined,
            location_id: locationId || undefined,
            low_stock_only: lowStockOnly || undefined,
            expired_only: expiredOnly || undefined,
            ...overrides,
        };
        Object.keys(params).forEach((k) => params[k] === undefined && delete params[k]);
        router.visit(route('inventory.stock.index'), { data: params });
    };

    const resetFilters = () => {
        setSearch('');
        setDepartment('');
        setMaterialType('');
        setLocationId('');
        setLowStockOnly(false);
        setExpiredOnly(false);
        router.visit(route('inventory.stock.index'), { data: {} });
    };

    return (
        <>
            <Head title="Stock Overview" />
            <PageHeader title="Current Stock Overview" />
            <Card sx={{ mb: 3 }}>
                <CardContent>
                    <Grid container spacing={2} sx={{ alignItems: 'center' }}>
                        <Grid size={{ xs: 12, md: 2 }}>
                            <TextField
                                select
                                fullWidth
                                label="Store"
                                size="small"
                                value={storeId || ''}
                                onChange={(e) => {
                                    // Locations are store-specific, so drop it when the store changes.
                                    setLocationId('');
                                    applyFilters({
                                        store_id: e.target.value || undefined,
                                        location_id: undefined,
                                    });
                                }}
                            >
                                <MenuItem value="">All Stores</MenuItem>
                                {stores.map((s) => (
                                    <MenuItem key={s.id} value={s.id}>
                                        {s.name}
                                    </MenuItem>
                                ))}
                            </TextField>
                        </Grid>
                        <Grid size={{ xs: 12, md: 2 }}>
                            <TextField
                                select
                                fullWidth
                                label="Location"
                                size="small"
                                value={locationId || ''}
                                disabled={!storeId}
                                helperText={!storeId ? 'Select a store first' : undefined}
                                onChange={(e) => setLocationId(e.target.value)}
                            >
                                <MenuItem value="">All Locations</MenuItem>
                                {locations.map((l) => (
                                    <MenuItem key={l.id} value={l.id}>
                                        {l.label}
                                    </MenuItem>
                                ))}
                            </TextField>
                        </Grid>
                        <Grid size={{ xs: 12, md: 3 }}>
                            <TextField
                                fullWidth
                                size="small"
                                label="Search"
                                placeholder="Name, code, lot no or cat no"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                onKeyDown={(e) => e.key === 'Enter' && applyFilters()}
                            />
                        </Grid>
                        <Grid size={{ xs: 12, md: 2 }}>
                            <TextField
                                select
                                fullWidth
                                size="small"
                                label="Department"
                                value={department}
                                onChange={(e) => setDepartment(e.target.value)}
                            >
                                <MenuItem value="">All Departments</MenuItem>
                                {DEPARTMENTS.map((d) => (
                                    <MenuItem key={d} value={d}>
                                        {d}
                                    </MenuItem>
                                ))}
                            </TextField>
                        </Grid>
                        <Grid size={{ xs: 12, md: 2 }}>
                            <TextField
                                select
                                fullWidth
                                size="small"
                                label="Material Type"
                                value={materialType}
                                onChange={(e) => setMaterialType(e.target.value)}
                            >
                                <MenuItem value="">All Types</MenuItem>
                                {MATERIAL_TYPES.map((t) => (
                                    <MenuItem key={t} value={t}>
                                        {t}
                                    </MenuItem>
                                ))}
                            </TextField>
                        </Grid>
                        <Grid size={{ xs: 12, md: 1 }}>
                            <FormControlLabel
                                control={
                                    <Switch
                                        checked={lowStockOnly}
                                        onChange={(e) => setLowStockOnly(e.target.checked)}
                                        size="small"
                                    />
                                }
                                label="Low Stock"
                                sx={{ m: 0 }}
                            />
                            <FormControlLabel
                                control={
                                    <Switch
                                        checked={expiredOnly}
                                        onChange={(e) => setExpiredOnly(e.target.checked)}
                                        size="small"
                                        color="error"
                                    />
                                }
                                label="Has Expired"
                                sx={{ m: 0 }}
                            />
                        </Grid>
                        <Grid size={{ xs: 12, md: 1 }}>
                            <Box sx={{ display: 'flex', gap: 1 }}>
                                <Button
                                    variant="contained"
                                    size="small"
                                    onClick={() => applyFilters()}
                                >
                                    Apply
                                </Button>
                                <Button variant="outlined" size="small" onClick={resetFilters}>
                                    Reset
                                </Button>
                            </Box>
                        </Grid>
                    </Grid>
                </CardContent>
            </Card>

            <Card sx={{ mb: 2 }}>
                <CardContent sx={{ display: 'flex', alignItems: 'baseline', gap: 2 }}>
                    <Typography variant="subtitle2" color="text.secondary">
                        Current stock value
                    </Typography>
                    <Typography variant="h6">{formatMoney(totalValue)} OMR</Typography>
                    {unpricedItems > 0 && (
                        <Typography variant="caption" color="warning.main">
                            {unpricedItems} item(s) have stock booked in without a unit price, which
                            counts as 0.
                        </Typography>
                    )}
                </CardContent>
            </Card>

            <Card>
                <CardContent sx={{ p: 0 }}>
                    <Table>
                        <TableHead>
                            <TableRow>
                                <TableCell>Item Code</TableCell>
                                <TableCell>Name</TableCell>
                                <TableCell>Department</TableCell>
                                <TableCell>Storage</TableCell>
                                <TableCell align="right">Stock (Base Units)</TableCell>
                                <TableCell align="right">Expired</TableCell>
                                <TableCell align="right">Min Level</TableCell>
                                <TableCell align="right">Value (OMR)</TableCell>
                                <TableCell>Alert</TableCell>
                                <TableCell />
                            </TableRow>
                        </TableHead>
                        <TableBody>
                            {stock.map(
                                ({
                                    item,
                                    total_base,
                                    expired_base,
                                    is_low_stock,
                                    value,
                                    unpriced_lots,
                                }) => (
                                    <TableRow key={item.id} hover>
                                        <TableCell>{item.item_code}</TableCell>
                                        <TableCell>
                                            <Typography variant="body2">{item.name}</Typography>
                                            {item.scientific_name && (
                                                <Typography
                                                    variant="caption"
                                                    color="text.secondary"
                                                    sx={{ fontStyle: 'italic' }}
                                                >
                                                    {item.scientific_name}
                                                </Typography>
                                            )}
                                        </TableCell>
                                        <TableCell>
                                            <Chip
                                                label={item.department}
                                                size="small"
                                                variant="outlined"
                                            />
                                        </TableCell>
                                        <TableCell>{item.storage_condition}</TableCell>
                                        <TableCell align="right">
                                            <Typography
                                                variant="body2"
                                                fontWeight={is_low_stock ? 'bold' : 'normal'}
                                                color={is_low_stock ? 'error' : 'inherit'}
                                            >
                                                {Number(total_base).toFixed(2)}{' '}
                                                {item.default_unit?.abbreviation}
                                            </Typography>
                                        </TableCell>
                                        <TableCell align="right">
                                            {expired_base > 0 ? (
                                                <Typography
                                                    variant="body2"
                                                    color="error"
                                                    fontWeight="bold"
                                                >
                                                    {Number(expired_base).toFixed(2)}{' '}
                                                    {item.default_unit?.abbreviation}
                                                </Typography>
                                            ) : (
                                                <Typography variant="body2" color="text.disabled">
                                                    —
                                                </Typography>
                                            )}
                                        </TableCell>
                                        <TableCell align="right">
                                            {item.minimum_stock_level}
                                        </TableCell>
                                        <TableCell align="right">
                                            {unpriced_lots > 0 ? (
                                                <Tooltip title="Some of this stock was booked in without a unit price">
                                                    <Typography
                                                        variant="body2"
                                                        color="warning.main"
                                                    >
                                                        {formatMoney(value)}*
                                                    </Typography>
                                                </Tooltip>
                                            ) : (
                                                formatMoney(value)
                                            )}
                                        </TableCell>
                                        <TableCell>
                                            <Box
                                                sx={{
                                                    display: 'flex',
                                                    gap: 0.5,
                                                    flexWrap: 'wrap',
                                                }}
                                            >
                                                <StockBadge isLowStock={is_low_stock} />
                                                {expired_base > 0 && (
                                                    <Chip
                                                        label="EXPIRED"
                                                        size="small"
                                                        color="error"
                                                        variant="outlined"
                                                    />
                                                )}
                                            </Box>
                                        </TableCell>
                                        <TableCell>
                                            <Button
                                                size="small"
                                                startIcon={<VisibilityIcon />}
                                                onClick={() =>
                                                    router.visit(
                                                        route('inventory.stock.card', item.id),
                                                    )
                                                }
                                            >
                                                Card
                                            </Button>
                                        </TableCell>
                                    </TableRow>
                                ),
                            )}
                            {stock.length === 0 && (
                                <TableRow>
                                    <TableCell colSpan={10} align="center">
                                        <Typography color="text.secondary">
                                            No stock data found.
                                        </Typography>
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </CardContent>
            </Card>
        </>
    );
};

const breadcrumbs = [
    { title: 'Inventory', link: null },
    { title: 'Current Stock', link: null },
];

StockIndex.layout = (page) => (
    <AuthenticatedLayout auth={page.props.auth} breadcrumbs={breadcrumbs}>
        {page}
    </AuthenticatedLayout>
);

export default StockIndex;
