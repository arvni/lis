import { useState } from 'react';
import { router } from '@inertiajs/react';
import {
    Alert,
    Box,
    Button,
    Chip,
    Dialog,
    DialogActions,
    DialogContent,
    DialogTitle,
    Divider,
    Grid,
    IconButton,
    MenuItem,
    Stack,
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableRow,
    TextField,
    ToggleButton,
    ToggleButtonGroup,
    Typography,
} from '@mui/material';
import { Delete as DeleteIcon } from '@mui/icons-material';
import { WEEKDAYS } from './constants';

const EMPTY_DAY = { title: '', is_working: '0', date_from: '', date_to: '' };

const formatDate = (date) =>
    new Date(`${date}T00:00:00`).toLocaleDateString(undefined, {
        weekday: 'short',
        year: 'numeric',
        month: 'short',
        day: 'numeric',
    });

const WorkingDaysDialog = ({ open, onClose, calendar, onChanged }) => {
    const [weekdays, setWeekdays] = useState(calendar.weekdays);
    const [day, setDay] = useState(EMPTY_DAY);
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);
    const canManage = calendar.can_manage;

    const options = (onSaved) => ({
        preserveState: true,
        preserveScroll: true,
        onStart: () => setSaving(true),
        onFinish: () => setSaving(false),
        onError: setErrors,
        onSuccess: () => {
            setErrors({});
            onSaved?.();
            onChanged();
        },
    });

    const saveWeekdays = () =>
        router.put(route('tat.workingWeekdays.update'), { weekdays }, options());

    const addDay = (e) => {
        e.preventDefault();
        router.post(
            route('tat.workingDayExceptions.store'),
            { ...day, date_to: day.date_to || null },
            options(() => setDay(EMPTY_DAY)),
        );
    };

    const removeDay = (id) =>
        router.delete(route('tat.workingDayExceptions.destroy', id), options());

    const field = (name) => ({
        value: day[name],
        onChange: (e) => setDay((prev) => ({ ...prev, [name]: e.target.value })),
        error: Boolean(errors[name]),
        helperText: errors[name],
        size: 'small',
        fullWidth: true,
    });

    return (
        <Dialog open={open} onClose={onClose} maxWidth="md" fullWidth>
            <DialogTitle>Working Days</DialogTitle>
            <DialogContent dividers>
                <Typography variant="subtitle2" gutterBottom>
                    Working week
                </Typography>
                <Stack direction="row" gap={2} sx={{ flexWrap: 'wrap', alignItems: 'center' }}>
                    <ToggleButtonGroup
                        value={weekdays}
                        onChange={(_, value) => setWeekdays(value)}
                        disabled={!canManage || saving}
                        color="primary"
                        size="small"
                        aria-label="Working week"
                    >
                        {WEEKDAYS.map((label, index) => (
                            <ToggleButton key={label} value={index}>
                                {label}
                            </ToggleButton>
                        ))}
                    </ToggleButtonGroup>
                    {canManage && (
                        <Button
                            variant="contained"
                            size="small"
                            onClick={saveWeekdays}
                            disabled={saving || weekdays.length === 0}
                        >
                            Save week
                        </Button>
                    )}
                </Stack>
                {errors.weekdays && (
                    <Alert severity="error" sx={{ mt: 1 }}>
                        {errors.weekdays}
                    </Alert>
                )}

                <Divider sx={{ my: 3 }} />

                <Typography variant="subtitle2" gutterBottom>
                    Holidays and extra working days
                </Typography>
                {canManage && (
                    <Box component="form" onSubmit={addDay} sx={{ my: 2 }}>
                        <Grid container spacing={2}>
                            <Grid size={{ xs: 12, sm: 6, md: 3 }}>
                                <TextField label="Title" required {...field('title')} />
                            </Grid>
                            <Grid size={{ xs: 12, sm: 6, md: 2 }}>
                                <TextField label="Type" select {...field('is_working')}>
                                    <MenuItem value="0">Day off</MenuItem>
                                    <MenuItem value="1">Working day</MenuItem>
                                </TextField>
                            </Grid>
                            <Grid size={{ xs: 12, sm: 6, md: 2.5 }}>
                                <TextField
                                    label="From"
                                    type="date"
                                    required
                                    slotProps={{ inputLabel: { shrink: true } }}
                                    {...field('date_from')}
                                />
                            </Grid>
                            <Grid size={{ xs: 12, sm: 6, md: 2.5 }}>
                                <TextField
                                    label="To (optional)"
                                    type="date"
                                    slotProps={{ inputLabel: { shrink: true } }}
                                    {...field('date_to')}
                                />
                            </Grid>
                            <Grid size={{ xs: 12, md: 2 }}>
                                <Button
                                    type="submit"
                                    variant="contained"
                                    fullWidth
                                    disabled={saving}
                                >
                                    Add
                                </Button>
                            </Grid>
                        </Grid>
                    </Box>
                )}
                {calendar.exceptions.length === 0 ? (
                    <Typography variant="body2" color="text.secondary">
                        No holidays or extra working days added yet.
                    </Typography>
                ) : (
                    <Table size="small">
                        <TableHead>
                            <TableRow>
                                <TableCell>Date</TableCell>
                                <TableCell>Title</TableCell>
                                <TableCell>Type</TableCell>
                                {canManage && <TableCell />}
                            </TableRow>
                        </TableHead>
                        <TableBody>
                            {calendar.exceptions.map((item) => (
                                <TableRow key={item.id}>
                                    <TableCell>{formatDate(item.date)}</TableCell>
                                    <TableCell>{item.title}</TableCell>
                                    <TableCell>
                                        <Chip
                                            size="small"
                                            label={item.is_working ? 'Working day' : 'Day off'}
                                            color={item.is_working ? 'success' : 'default'}
                                        />
                                    </TableCell>
                                    {canManage && (
                                        <TableCell align="right">
                                            <IconButton
                                                size="small"
                                                aria-label={`Remove ${item.title} ${item.date}`}
                                                onClick={() => removeDay(item.id)}
                                                disabled={saving}
                                            >
                                                <DeleteIcon fontSize="small" />
                                            </IconButton>
                                        </TableCell>
                                    )}
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
            </DialogContent>
            <DialogActions>
                <Button onClick={onClose}>Close</Button>
            </DialogActions>
        </Dialog>
    );
};

export default WorkingDaysDialog;
