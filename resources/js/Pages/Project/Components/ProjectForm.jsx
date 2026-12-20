import {
    Button,
    Dialog,
    DialogActions,
    DialogContent,
    DialogTitle,
    Stack,
    TextField,
} from '@mui/material';
import { useForm } from '@inertiajs/react';
import PropTypes from 'prop-types';
import SelectSearch from '@/Components/SelectSearch';

const ProjectForm = ({ project = null, onClose }) => {
    const { data, setData, transform, post, put, processing, errors } = useForm({
        name: project?.name ?? '',
        referrer: project?.referrer
            ? { id: project.referrer.id, name: project.referrer.fullName }
            : null,
        reference_no: project?.reference_no ?? '',
        notes: project?.notes ?? '',
    });

    const handleSubmit = (e) => {
        e.preventDefault();
        transform(({ referrer, ...rest }) => ({ ...rest, referrer_id: referrer?.id ?? null }));
        const options = { preserveScroll: true, onSuccess: onClose };
        if (project) put(route('projects.update', project.id), options);
        else post(route('projects.store'), options);
    };

    return (
        <Dialog open onClose={onClose} maxWidth="sm" fullWidth>
            <form onSubmit={handleSubmit}>
                <DialogTitle>{project ? 'Edit Project' : 'New Project'}</DialogTitle>
                <DialogContent>
                    <Stack spacing={2.5} sx={{ pt: 1 }}>
                        <TextField
                            label="Project name"
                            value={data.name}
                            onChange={(e) => setData('name', e.target.value)}
                            error={Boolean(errors.name)}
                            helperText={errors.name || 'Printed as the title of its invoices'}
                            required
                            autoFocus
                            fullWidth
                        />
                        <SelectSearch
                            name="referrer"
                            label="Referrer"
                            value={data.referrer}
                            url={route('api.referrers.list')}
                            onChange={(e) => setData('referrer', e.target.value)}
                            error={Boolean(errors.referrer_id)}
                            helperText={errors.referrer_id || 'Every invoice is billed to them'}
                            required
                            fullWidth
                        />
                        <TextField
                            label="Reference no."
                            value={data.reference_no}
                            onChange={(e) => setData('reference_no', e.target.value)}
                            error={Boolean(errors.reference_no)}
                            helperText={errors.reference_no || 'Optional: contract or PO number'}
                            fullWidth
                        />
                        <TextField
                            label="Notes"
                            value={data.notes}
                            onChange={(e) => setData('notes', e.target.value)}
                            error={Boolean(errors.notes)}
                            helperText={errors.notes}
                            multiline
                            minRows={2}
                            fullWidth
                        />
                    </Stack>
                </DialogContent>
                <DialogActions sx={{ px: 3, pb: 2 }}>
                    <Button onClick={onClose} disabled={processing}>
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        variant="contained"
                        disabled={processing || !data.name || !data.referrer}
                    >
                        {project ? 'Save' : 'Create'}
                    </Button>
                </DialogActions>
            </form>
        </Dialog>
    );
};

ProjectForm.propTypes = {
    project: PropTypes.object,
    onClose: PropTypes.func.isRequired,
};

export default ProjectForm;
