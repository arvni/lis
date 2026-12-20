import { useEffect, useState } from 'react';
import {
    Alert,
    Button,
    Checkbox,
    Dialog,
    DialogActions,
    DialogContent,
    DialogTitle,
    LinearProgress,
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableRow,
    TextField,
    Typography,
} from '@mui/material';
import { router } from '@inertiajs/react';
import axios from 'axios';
import PropTypes from 'prop-types';
import { formatDay } from '../constants';

const AddAcceptancesDialog = ({ project, onClose }) => {
    const [search, setSearch] = useState('');
    const [rows, setRows] = useState([]);
    const [total, setTotal] = useState(0);
    const [loading, setLoading] = useState(true);
    const [failed, setFailed] = useState(false);
    const [selected, setSelected] = useState([]);
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        const controller = new AbortController();
        const timer = setTimeout(
            () => {
                setLoading(true);
                axios
                    .get(route('api.projects.availableAcceptances', project.id), {
                        params: { search },
                        signal: controller.signal,
                    })
                    .then(({ data }) => {
                        setRows(data.data);
                        setTotal(data.total);
                        setFailed(false);
                        setLoading(false);
                    })
                    .catch((error) => {
                        if (axios.isCancel(error)) return;
                        setFailed(true);
                        setLoading(false);
                    });
            },
            search ? 300 : 0,
        );

        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [project.id, search]);

    const toggle = (id) =>
        setSelected((prev) => (prev.includes(id) ? prev.filter((i) => i !== id) : [...prev, id]));

    const allShown = rows.length > 0 && rows.every((row) => selected.includes(row.id));
    const toggleShown = () => {
        const shown = rows.map((row) => row.id);
        setSelected((prev) =>
            allShown ? prev.filter((id) => !shown.includes(id)) : [...new Set([...prev, ...shown])],
        );
    };

    const handleAdd = () =>
        router.post(
            route('projects.acceptances.store', project.id),
            { acceptance_ids: selected },
            {
                preserveScroll: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
                onSuccess: onClose,
            },
        );

    return (
        <Dialog open onClose={onClose} maxWidth="md" fullWidth>
            <DialogTitle>Add acceptances to {project.name}</DialogTitle>
            <DialogContent>
                <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>
                    Acceptances of {project.referrer?.fullName} that are not invoiced and not in
                    another project. Once added they no longer follow TAT.
                </Typography>
                <TextField
                    label="Search"
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    size="small"
                    fullWidth
                />
                <LinearProgress sx={{ my: 1, visibility: loading ? 'visible' : 'hidden' }} />
                {failed && <Alert severity="error">Could not load the acceptances.</Alert>}
                {!failed && !loading && rows.length === 0 && (
                    <Alert severity="info">No acceptances to add.</Alert>
                )}
                {rows.length > 0 && (
                    <Table size="small">
                        <TableHead>
                            <TableRow>
                                <TableCell padding="checkbox">
                                    <Checkbox
                                        checked={allShown}
                                        indeterminate={!allShown && selected.length > 0}
                                        onChange={toggleShown}
                                        slotProps={{ input: { 'aria-label': 'Select all shown' } }}
                                    />
                                </TableCell>
                                <TableCell>Acceptance</TableCell>
                                <TableCell>Patient</TableCell>
                                <TableCell>Reference</TableCell>
                                <TableCell>Date</TableCell>
                                <TableCell>Status</TableCell>
                            </TableRow>
                        </TableHead>
                        <TableBody>
                            {rows.map((row) => (
                                <TableRow
                                    key={row.id}
                                    hover
                                    onClick={() => toggle(row.id)}
                                    sx={{ cursor: 'pointer' }}
                                >
                                    <TableCell padding="checkbox">
                                        <Checkbox
                                            checked={selected.includes(row.id)}
                                            slotProps={{
                                                input: {
                                                    'aria-label': `Select acceptance ${row.id}`,
                                                },
                                            }}
                                        />
                                    </TableCell>
                                    <TableCell>#{row.id}</TableCell>
                                    <TableCell>{row.patient_name}</TableCell>
                                    <TableCell>{row.reference_code || '—'}</TableCell>
                                    <TableCell>{formatDay(row.created_at)}</TableCell>
                                    <TableCell>{row.status}</TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                {total > rows.length && (
                    <Typography variant="caption" color="text.secondary">
                        Showing {rows.length} of {total}. Search to find the others.
                    </Typography>
                )}
            </DialogContent>
            <DialogActions sx={{ px: 3, pb: 2 }}>
                <Button onClick={onClose} disabled={saving}>
                    Cancel
                </Button>
                <Button
                    variant="contained"
                    onClick={handleAdd}
                    disabled={saving || selected.length === 0}
                >
                    Add {selected.length || ''} to project
                </Button>
            </DialogActions>
        </Dialog>
    );
};

AddAcceptancesDialog.propTypes = {
    project: PropTypes.object.isRequired,
    onClose: PropTypes.func.isRequired,
};

export default AddAcceptancesDialog;
