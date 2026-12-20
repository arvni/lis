import { Alert, Button } from '@mui/material';
import { Link } from '@inertiajs/react';
import PropTypes from 'prop-types';

/** Stands in for the payments of an acceptance that is billed through its project. */
const ProjectBilling = ({ project = null, invoice = null, amount }) => (
    <Alert
        severity="info"
        action={
            project?.canView && (
                <Button
                    component={Link}
                    href={route('projects.show', project.id)}
                    color="inherit"
                    size="small"
                >
                    Open project
                </Button>
            )
        }
    >
        This acceptance (OMR {Number(amount).toFixed(3)}) is billed through project{' '}
        <strong>{project?.name}</strong>.{' '}
        {invoice
            ? `It is on an invoice with status "${invoice.status}", together with the project's other acceptances. Payments are recorded on that invoice.`
            : 'It is not on an invoice yet. Finance generates it from the project page.'}
    </Alert>
);

ProjectBilling.propTypes = {
    project: PropTypes.object,
    invoice: PropTypes.object,
    amount: PropTypes.number.isRequired,
};

export default ProjectBilling;
