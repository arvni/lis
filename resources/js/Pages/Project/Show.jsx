import { useState } from 'react';
import { Button, Chip, Grid, Paper, Typography } from '@mui/material';
import { Add, Edit } from '@mui/icons-material';
import { router, usePage } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import AlertComponent from '@/Components/AlertComponent';
import PageHeader from '@/Components/PageHeader';
import AcceptancesTable from './Components/AcceptancesTable';
import AddAcceptancesDialog from './Components/AddAcceptancesDialog';
import ConfirmDialog from './Components/ConfirmDialog';
import InvoicesTable from './Components/InvoicesTable';
import ProjectForm from './Components/ProjectForm';
import { PROJECT_STATUS_COLORS, formatMoney } from './constants';

const Detail = ({ label, value }) => (
    <Grid size={{ xs: 12, sm: 6, md: 3 }}>
        <Typography variant="caption" color="text.secondary">
            {label}
        </Typography>
        <Typography sx={{ overflowWrap: 'anywhere' }}>{value || '—'}</Typography>
    </Grid>
);

const Show = () => {
    const {
        project,
        acceptances,
        invoices,
        canViewFinancials,
        canEdit,
        canGenerateInvoice,
        canEditInvoice,
        canViewInvoice,
        canEditInvoiced,
        success,
        status,
        errors,
    } = usePage().props;
    const [dialog, setDialog] = useState(null); // 'edit' | 'add'
    const [confirm, setConfirm] = useState(null);
    const [processing, setProcessing] = useState(false);

    const isOpen = project.status === 'open';
    const billing = project.referrer?.billingInfo ?? {};

    const send = (method, url, data = {}) =>
        router.visit(url, {
            method,
            data,
            preserveScroll: true,
            preserveState: true,
            onStart: () => setProcessing(true),
            onFinish: () => {
                setProcessing(false);
                setConfirm(null);
            },
        });

    const askGenerate = (selected) => {
        const total = selected.reduce((sum, a) => sum + Number(a.amount ?? 0), 0);
        setConfirm({
            title: 'Generate invoice',
            message: `One invoice for ${selected.length} acceptance(s)${
                canViewFinancials ? `, OMR ${formatMoney(total)},` : ''
            } billed to ${billing.name || project.referrer?.fullName}.`,
            confirmLabel: 'Generate invoice',
            onConfirm: () =>
                send('post', route('projects.invoices.store', project.id), {
                    acceptance_ids: selected.map((a) => a.id),
                }),
        });
    };

    const askTakeOff = (row) =>
        setConfirm({
            title: `Take #${row.id} off ${row.invoice_no}`,
            message:
                'Its lines leave the invoice and it can be invoiced again. If it is the last acceptance, the invoice is cancelled.',
            confirmLabel: 'Take off',
            onConfirm: () =>
                send(
                    'delete',
                    route('projects.invoices.acceptances.destroy', [
                        project.id,
                        row.invoice_id,
                        row.id,
                    ]),
                ),
        });

    const askRemove = (row) =>
        setConfirm({
            title: `Remove #${row.id} from the project`,
            message: `It follows its TAT again, counted from its registration date, so it may show as late.${
                row.invoice_id ? ` It also leaves invoice ${row.invoice_no}.` : ''
            }`,
            confirmLabel: 'Remove',
            onConfirm: () =>
                send('delete', route('projects.acceptances.destroy', [project.id, row.id])),
        });

    const askCancel = () =>
        setConfirm({
            title: 'Cancel project',
            message:
                'All its acceptances leave the project and follow their TAT again, so some may show as late. A project with active invoices cannot be cancelled.',
            confirmLabel: 'Cancel project',
            onConfirm: () => send('post', route('projects.cancel', project.id)),
        });

    return (
        <>
            <AlertComponent success={success} status={status} errors={errors} />
            <PageHeader
                title={project.name}
                subtitle={
                    <Chip
                        label={project.status}
                        size="small"
                        color={PROJECT_STATUS_COLORS[project.status]}
                    />
                }
                actions={
                    canEdit && (
                        <>
                            <Button startIcon={<Edit />} onClick={() => setDialog('edit')}>
                                Edit
                            </Button>
                            {isOpen && (
                                <>
                                    <Button color="error" onClick={askCancel}>
                                        Cancel project
                                    </Button>
                                    <Button
                                        disabled={processing}
                                        onClick={() =>
                                            send('post', route('projects.close', project.id))
                                        }
                                    >
                                        Close
                                    </Button>
                                    <Button
                                        variant="contained"
                                        startIcon={<Add />}
                                        onClick={() => setDialog('add')}
                                    >
                                        Add acceptances
                                    </Button>
                                </>
                            )}
                            {project.status === 'closed' && (
                                <Button
                                    variant="contained"
                                    disabled={processing}
                                    onClick={() =>
                                        send('post', route('projects.reopen', project.id))
                                    }
                                >
                                    Reopen
                                </Button>
                            )}
                        </>
                    )
                }
            />

            <Paper sx={{ p: 2, mb: 3 }}>
                <Grid container spacing={2}>
                    <Detail label="Referrer" value={project.referrer?.fullName} />
                    <Detail label="Billing name" value={billing.name} />
                    <Detail
                        label="Billing address"
                        value={[billing.address, billing.city, billing.country]
                            .filter(Boolean)
                            .join(', ')}
                    />
                    <Detail label="Billing phone" value={billing.phone} />
                    <Detail label="VATIN" value={billing.vatIn} />
                    <Detail label="Reference no." value={project.reference_no} />
                    <Detail label="Created by" value={project.creator?.name} />
                    <Detail label="Notes" value={project.notes} />
                </Grid>
            </Paper>

            <AcceptancesTable
                acceptances={acceptances}
                invoices={invoices}
                isOpen={isOpen}
                processing={processing}
                canViewFinancials={canViewFinancials}
                canEdit={canEdit}
                canGenerateInvoice={canGenerateInvoice}
                canEditInvoice={canEditInvoice}
                canEditInvoiced={canEditInvoiced}
                onGenerate={askGenerate}
                onAddToInvoice={(invoiceId, ids) =>
                    send(
                        'post',
                        route('projects.invoices.acceptances.store', [project.id, invoiceId]),
                        { acceptance_ids: ids },
                    )
                }
                onTakeOffInvoice={askTakeOff}
                onRemove={askRemove}
            />

            <InvoicesTable
                invoices={invoices}
                canViewFinancials={canViewFinancials}
                canViewInvoice={canViewInvoice}
            />

            {dialog === 'edit' && <ProjectForm project={project} onClose={() => setDialog(null)} />}
            {dialog === 'add' && (
                <AddAcceptancesDialog project={project} onClose={() => setDialog(null)} />
            )}
            {confirm && (
                <ConfirmDialog
                    {...confirm}
                    processing={processing}
                    onClose={() => setConfirm(null)}
                />
            )}
        </>
    );
};

Show.layout = (page) => (
    <AuthenticatedLayout
        auth={page.props.auth}
        breadcrumbs={[
            { title: 'Projects', link: route('projects.index'), icon: null },
            { title: page.props.project.name, link: null, icon: null },
        ]}
    >
        {page}
    </AuthenticatedLayout>
);

export default Show;
