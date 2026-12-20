import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Box, Divider } from '@mui/material';
import { CloudSync, Sms, Sync } from '@mui/icons-material';
import React, { useMemo, useState } from 'react';
import PatientInfo from '@/Pages/Patient/Components/PatientInfo';
import Prescription from './Components/Prescription';
import Payment from './Components/Payment';
import Button from '@mui/material/Button';
import { Head, router } from '@inertiajs/react';
import { useSnackbar } from 'notistack';
import PageHeader from '@/Components/PageHeader.jsx';
import InlineTagManager from '@/Components/InlineTagManager';
import StatusChip from './Show/StatusChip';
import PriorityChanger from './Show/PriorityChanger';
import SummaryCards from './Show/SummaryCards';
import QuickActions from './Show/QuickActions';
import ReportSamplingSection from './Show/ReportSamplingSection';
import DoctorInfoSection from './Show/DoctorInfoSection';
import TestItemsSection from './Show/TestItemsSection';
import SamplesSection from './Show/SamplesSection';

const Show = ({
    acceptance,
    patient,
    acceptanceItems,
    invoice,
    minAllowablePayment = 0,
    canEdit,
    status,
    canPrintBarcode,
    canCheckStatus,
    canSyncWithProvider = false,
    canResendReportMessage = false,
    canUpdatePriority,
    canEditItemPrices,
    canViewFinancials = false,
    canCreatePayment = false,
    maxDiscount = 0,
    discountCard = null,
    canApplyDiscountCard = false,
    related = {},
    errors = {},
}) => {
    // State
    const [expanded, setExpanded] = useState({
        patient: true,
        report: true,
        doctor: true,
        items: true,
        samples: true,
        prescription: false,
        payment: true,
    });

    const { enqueueSnackbar } = useSnackbar();

    const [promotingTests, setPromotingTests] = useState(null); // array of selected tests
    const [promoteErrors, setPromoteErrors] = useState(null); // server validation errors
    const [editingPrices, setEditingPrices] = useState(false);
    const [editItem, setEditItem] = useState({ open: false, mode: null, test: null, panel: null });
    const [syncing, setSyncing] = useState(false);
    const [resending, setResending] = useState(false);

    const handleResendReportMessage = () => {
        router.post(
            route('acceptances.resendReportMessage', acceptance.id),
            {},
            {
                preserveScroll: true,
                preserveState: true,
                only: ['success', 'status', 'errors'],
                onStart: () => setResending(true),
                onFinish: () => setResending(false),
                onError: reportErrors,
            },
        );
    };

    const handleSyncWithProvider = () => {
        router.post(
            route('acceptances.syncWithProvider', acceptance.id),
            {},
            {
                preserveScroll: true,
                preserveState: true,
                only: ['success', 'status', 'errors'],
                onStart: () => setSyncing(true),
                onFinish: () => setSyncing(false),
                onError: reportErrors,
            },
        );
    };

    const handleEditTest = (id) => {
        const test = (acceptance?.acceptance_items?.tests || []).find((t) => t.id === id);
        if (test) setEditItem({ open: true, mode: 'editTest', test, panel: null });
    };

    const handleEditPanel = (id) => {
        const panel = (acceptance?.acceptance_items?.panels || []).find((p) => p.id === id);
        if (panel) setEditItem({ open: true, mode: 'editPanel', test: null, panel });
    };

    const closeEditItem = () => setEditItem({ open: false, mode: null, test: null, panel: null });

    // The item editor closes itself on submit, and eject has no dialog of its
    // own, so their failures go to the snackbar.
    const reportErrors = (errs) =>
        Object.values(errs ?? {})
            .flat()
            .forEach((message) => message && enqueueSnackbar(message, { variant: 'error' }));

    const submitEditedTest = (testItem) => {
        router.put(
            route('acceptances.updateItem', acceptance.id),
            { tests: [testItem] },
            {
                preserveScroll: true,
                onSuccess: closeEditItem,
                onError: reportErrors,
            },
        );
    };

    const submitEditedPanel = (panelItem) => {
        router.put(
            route('acceptances.updateItem', acceptance.id),
            { panels: [panelItem] },
            {
                preserveScroll: true,
                onSuccess: closeEditItem,
                onError: reportErrors,
            },
        );
    };

    const handleEjectPanel = (panel) => {
        const firstItem = panel.acceptanceItems?.[0];
        if (!firstItem) return;
        router.put(
            route('acceptanceItems.ejectPanel', {
                acceptance: acceptance.id,
                acceptanceItem: firstItem.id,
            }),
            {},
            {
                preserveState: true,
                // The endpoint rejects an item that is not part of a panel; without
                // this the rejection was dropped and the click looked like a no-op.
                only: ['acceptance'],
                onError: reportErrors,
            },
        );
    };

    const closePromoteDialog = () => {
        setPromotingTests(null);
        setPromoteErrors(null);
    };

    const handlePromoteToPanel = (panelMethodTestIds) => {
        if (!promotingTests?.length) return;
        setPromoteErrors(null);
        router.put(
            route('acceptances.promoteToPanel', { acceptance: acceptance.id }),
            {
                acceptance_item_ids: promotingTests.map((t) => t.id),
                panel_method_tests: panelMethodTestIds,
            },
            {
                preserveState: true,
                // `errors` is an always-prop, so it survives this partial reload.
                only: ['acceptance'],
                onSuccess: closePromoteDialog,
                onError: (errs) => setPromoteErrors(errs),
            },
        );
    };

    // Handle accordion expansion
    const handleAccordionChange = (panel) => (event, isExpanded) => {
        setExpanded({ ...expanded, [panel]: isExpanded });
    };

    // Calculate totals
    const totals = useMemo(() => {
        const total = acceptanceItems.reduce((acc, item) => acc + (parseFloat(item.price) || 0), 0);
        const discount = acceptanceItems.reduce(
            (acc, item) => acc + (parseFloat(item.discount) || 0),
            0,
        );
        const netTotal = total - discount;
        const paid = invoice?.payments
            ? invoice.payments.reduce((acc, payment) => acc + (parseFloat(payment.price) || 0), 0)
            : 0;
        const remaining = netTotal - paid;
        return {
            total,
            discount,
            netTotal,
            paid,
            remaining,
            items: acceptanceItems.length,
        };
    }, [acceptanceItems, invoice]);

    // Get the active report methods
    const activeReportMethods = Object.keys(acceptance?.howReport || {}).filter(
        (method) => ['print', 'sms', 'whatsapp'].includes(method) && acceptance.howReport[method],
    );

    return (
        <Box
            sx={{
                p: { xs: '0.5em', sm: '1em', md: '1.5em' },
                backgroundColor: 'background.default',
                borderRadius: 2,
                boxShadow: { xs: 0, md: 1 },
            }}
        >
            <Head title={`Acceptance #${acceptance.id}`} />
            <PageHeader
                title={`Acceptance #${acceptance.id}`}
                subtitle={`Created: ${new Date(acceptance.created_at).toLocaleString()}`}
                actions={[
                    <StatusChip key="status" status={acceptance.status} />,
                    <PriorityChanger
                        key="priority"
                        acceptance={acceptance}
                        canUpdatePriority={canUpdatePriority}
                    />,
                    canCheckStatus && (
                        <Button
                            key="check-status"
                            variant="outlined"
                            startIcon={<Sync />}
                            onClick={() => {
                                router.put(
                                    route('acceptances.checkStatus', acceptance.id),
                                    {},
                                    {
                                        preserveState: true,
                                        only: ['acceptance', 'success', 'status'],
                                    },
                                );
                            }}
                        >
                            Check Status
                        </Button>
                    ),
                    canSyncWithProvider && (
                        <Button
                            key="sync-provider"
                            variant="outlined"
                            startIcon={<CloudSync />}
                            disabled={syncing}
                            onClick={handleSyncWithProvider}
                        >
                            {syncing ? 'Syncing…' : 'Sync with Provider'}
                        </Button>
                    ),
                    canResendReportMessage && (
                        <Button
                            key="resend-report-message"
                            variant="outlined"
                            startIcon={<Sms />}
                            disabled={resending}
                            onClick={handleResendReportMessage}
                        >
                            {resending ? 'Sending…' : 'Resend Report SMS'}
                        </Button>
                    ),
                ]}
            />

            <Box sx={{ mb: 2 }}>
                <InlineTagManager
                    initialTags={acceptance?.tags || []}
                    updateUrl={route('acceptances.tags.update', acceptance.id)}
                    entityType="acceptance"
                />
            </Box>

            {/* Header with status and basic info */}
            <SummaryCards
                totals={totals}
                showFinancials={canViewFinancials}
                billedOnProject={Boolean(related.project)}
            />
            <QuickActions
                acceptance={acceptance}
                canEdit={canEdit}
                canPrintBarcode={canPrintBarcode}
                canViewFinancials={canViewFinancials}
                invoiceId={related.invoiceId}
                referrerOrders={related.referrerOrders}
                project={related.project}
            />

            <Divider sx={{ my: 4 }} />

            {/* Patient Information */}
            <PatientInfo
                patient={patient}
                showDocuments
                defaultExpanded={expanded.patient}
                viewPatient
            />

            {/* Report & Sampling Information */}
            <ReportSamplingSection
                acceptance={acceptance}
                expanded={expanded.report}
                onChange={handleAccordionChange('report')}
                activeReportMethods={activeReportMethods}
                referrerId={related.referrerId}
            />

            <SamplesSection
                acceptanceId={acceptance.id}
                samples={related.samples}
                canListSamples={related.canListSamples}
                expanded={expanded.samples}
                onChange={handleAccordionChange('samples')}
            />

            {/* Doctor Information */}
            <DoctorInfoSection
                acceptance={acceptance}
                expanded={expanded.doctor}
                onChange={handleAccordionChange('doctor')}
            />

            {/* Acceptance Items */}
            <TestItemsSection
                acceptance={acceptance}
                patient={patient}
                totals={totals}
                expanded={expanded.items}
                onChange={handleAccordionChange('items')}
                canEditItemPrices={canEditItemPrices}
                canViewFinancials={canViewFinancials}
                maxDiscount={maxDiscount}
                promotingTests={promotingTests}
                setPromotingTests={setPromotingTests}
                promoteErrors={promoteErrors}
                onClosePromote={closePromoteDialog}
                onPromoteToPanel={handlePromoteToPanel}
                onEjectPanel={handleEjectPanel}
                onEditTest={handleEditTest}
                onEditPanel={handleEditPanel}
                editingPrices={editingPrices}
                setEditingPrices={setEditingPrices}
                editItem={editItem}
                closeEditItem={closeEditItem}
                onSubmitTest={submitEditedTest}
                onSubmitPanel={submitEditedPanel}
                discountCard={discountCard}
                canApplyDiscountCard={canApplyDiscountCard}
                errors={errors}
            />

            {/* Prescription */}
            <Box sx={{ mt: 2 }}>
                <Prescription
                    prescription={acceptance.prescription}
                    acceptance={acceptance}
                    defaultExpanded={expanded.prescription}
                />
            </Box>

            {/* Payment Information — the invoice and its payments are money, so
                they are only rendered for those allowed to see them. */}
            {canViewFinancials && (
                <Box sx={{ mt: 2 }}>
                    <Payment
                        patient={patient}
                        acceptance={acceptance}
                        acceptanceItems={acceptanceItems}
                        invoice={invoice}
                        status={status}
                        minAllowablePayment={minAllowablePayment}
                        canCreatePayment={canCreatePayment}
                        defaultExpanded={expanded.payment}
                        project={related.project}
                    />
                </Box>
            )}
        </Box>
    );
};

Show.layout = (page) => (
    <AuthenticatedLayout
        auth={page.props.auth}
        breadcrumbs={[
            {
                title: 'Patients',
                link: route('patients.index'),
                icon: null,
            },
            {
                title: page.props.patient.fullName,
                link: route('patients.show', page.props.patient.id),
                icon: null,
            },
            {
                title: 'Acceptances',
                link: route('acceptances.index', { patient_id: page.props.patient.id }),
                icon: null,
            },
            {
                title: `Acceptance #${page?.props?.acceptance?.id}`,
                link: '',
                icon: null,
            },
        ]}
    >
        {page}
    </AuthenticatedLayout>
);

export default Show;
