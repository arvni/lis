import { Box, Chip, Tooltip } from '@mui/material';
import Button from '@mui/material/Button';
import { Link } from '@inertiajs/react';
import {
    AccountTree,
    AssignmentInd,
    Print,
    PlaylistAddCheck,
    ReceiptLong,
    Science,
} from '@mui/icons-material';
import { BarcodeIcon } from 'lucide-react';

const QuickActions = ({
    acceptance,
    canEdit,
    canPrintBarcode,
    canViewFinancials = false,
    invoiceId = null,
    referrerOrders = [],
    project = null,
}) => (
    <Box sx={{ display: 'flex', flexWrap: 'wrap', gap: 1, mt: 2 }}>
        {/* The receipt prints prices and payments, so the button follows the
            same permission the route enforces rather than 403-ing on click. */}
        {canViewFinancials && (
            <Tooltip title="Print Receipt">
                <Button
                    variant="outlined"
                    startIcon={<Print />}
                    href={route('acceptances.print', acceptance.id)}
                    component={Link}
                >
                    Print Receipt
                </Button>
            </Tooltip>
        )}
        {canEdit && (
            <Tooltip title="Edit Acceptance">
                <Button
                    variant="outlined"
                    color="secondary"
                    startIcon={<PlaylistAddCheck />}
                    href={route('acceptances.edit', acceptance.id)}
                >
                    Edit
                </Button>
            </Tooltip>
        )}
        {canPrintBarcode && (
            <Tooltip title="Print Barcodes">
                <Button
                    variant="outlined"
                    color="info"
                    target="_blank"
                    startIcon={<BarcodeIcon />}
                    href={route('acceptances.barcodes', acceptance.id)}
                >
                    Print Barcodes
                </Button>
            </Tooltip>
        )}
        <Tooltip title="Print Samples Sheet">
            <Button
                variant="outlined"
                color="success"
                startIcon={<Science />}
                href={route('acceptances.printSamples', acceptance.id)}
                component={Link}
            >
                Print Samples
            </Button>
        </Tooltip>
        {/* Offered only when the server says the user may open the target page. */}
        {invoiceId && (
            <Tooltip title="Open Invoice">
                <Button
                    variant="outlined"
                    startIcon={<ReceiptLong />}
                    href={route('invoices.show', invoiceId)}
                    component={Link}
                >
                    Invoice
                </Button>
            </Tooltip>
        )}
        {project &&
            (project.canView ? (
                <Tooltip title="Open Project">
                    <Button
                        variant="outlined"
                        startIcon={<AccountTree />}
                        href={route('projects.show', project.id)}
                        component={Link}
                    >
                        Project: {project.name}
                    </Button>
                </Tooltip>
            ) : (
                <Chip icon={<AccountTree />} label={`Project: ${project.name}`} />
            ))}
        {referrerOrders.map((order) => (
            <Tooltip
                key={order.id}
                title={`Open Referrer Order${order.status ? ` (${order.status})` : ''}`}
            >
                <Button
                    variant="outlined"
                    startIcon={<AssignmentInd />}
                    href={route('referrer-orders.show', order.id)}
                    component={Link}
                >
                    {referrerOrders.length > 1
                        ? `Referrer Order ${order.order_id}`
                        : 'Referrer Order'}
                </Button>
            </Tooltip>
        ))}
    </Box>
);

export default QuickActions;
