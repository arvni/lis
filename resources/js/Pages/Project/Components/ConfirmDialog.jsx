import { Button, Dialog, DialogActions, DialogContent, DialogTitle } from '@mui/material';
import PropTypes from 'prop-types';

const ConfirmDialog = ({
    title,
    message,
    confirmLabel,
    processing = false,
    onConfirm,
    onClose,
}) => (
    <Dialog open onClose={onClose} maxWidth="xs" fullWidth>
        <DialogTitle>{title}</DialogTitle>
        <DialogContent>{message}</DialogContent>
        <DialogActions sx={{ px: 3, pb: 2 }}>
            <Button onClick={onClose} disabled={processing}>
                Back
            </Button>
            <Button variant="contained" onClick={onConfirm} disabled={processing}>
                {confirmLabel}
            </Button>
        </DialogActions>
    </Dialog>
);

ConfirmDialog.propTypes = {
    title: PropTypes.string.isRequired,
    message: PropTypes.node.isRequired,
    confirmLabel: PropTypes.string.isRequired,
    processing: PropTypes.bool,
    onConfirm: PropTypes.func.isRequired,
    onClose: PropTypes.func.isRequired,
};

export default ConfirmDialog;
