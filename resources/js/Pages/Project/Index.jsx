import { useCallback, useState } from 'react';
import { Button, Chip, IconButton, Link as MuiLink, Stack, Tooltip } from '@mui/material';
import { Add, Delete, Edit, RemoveRedEye } from '@mui/icons-material';
import { Link, router, usePage } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import TableLayout from '@/Layouts/TableLayout';
import Filter from '@/Components/SearchFilter';
import DeleteForm from '@/Components/DeleteForm';
import PageHeader from '@/Components/PageHeader';
import ProjectForm from './Components/ProjectForm';
import { PROJECT_STATUS_COLORS, formatDay } from './constants';

const Index = () => {
    const {
        projects,
        requestInputs,
        success,
        status,
        errors,
        canCreate,
        canView,
        canEdit,
        canDelete,
    } = usePage().props;
    const [form, setForm] = useState(null); // { project } while adding or editing
    const [deleting, setDeleting] = useState(null);
    const [loading, setLoading] = useState(false);

    const columns = [
        {
            field: 'name',
            headerName: 'Project',
            flex: 1,
            minWidth: 200,
            renderCell: ({ row }) =>
                canView ? (
                    <MuiLink component={Link} href={route('projects.show', row.id)}>
                        {row.name}
                    </MuiLink>
                ) : (
                    row.name
                ),
        },
        {
            field: 'referrer',
            headerName: 'Referrer',
            flex: 1,
            minWidth: 180,
            sortable: false,
            valueGetter: (value) => value?.fullName,
        },
        {
            field: 'status',
            headerName: 'Status',
            width: 120,
            renderCell: ({ value }) => (
                <Chip label={value} size="small" color={PROJECT_STATUS_COLORS[value]} />
            ),
        },
        {
            field: 'acceptances_count',
            headerName: 'Acceptances',
            type: 'number',
            width: 120,
            sortable: false,
        },
        {
            field: 'not_invoiced',
            headerName: 'Not invoiced',
            type: 'number',
            width: 120,
            sortable: false,
            valueGetter: (_, row) => row.acceptances_count - row.invoiced_count,
        },
        {
            field: 'invoices_count',
            headerName: 'Invoices',
            type: 'number',
            width: 100,
            sortable: false,
        },
        {
            field: 'created_at',
            headerName: 'Created',
            width: 130,
            renderCell: ({ value }) => formatDay(value),
        },
        {
            field: 'id',
            headerName: 'Actions',
            width: 150,
            sortable: false,
            renderCell: ({ row }) => (
                <Stack direction="row" spacing={0.5}>
                    {canView && (
                        <Tooltip title="View Project">
                            <IconButton
                                component={Link}
                                href={route('projects.show', row.id)}
                                size="small"
                                color="info"
                                aria-label={`View ${row.name}`}
                            >
                                <RemoveRedEye />
                            </IconButton>
                        </Tooltip>
                    )}
                    {canEdit && (
                        <Tooltip title="Edit Project">
                            <IconButton
                                onClick={() => setForm({ project: row })}
                                size="small"
                                color="primary"
                                aria-label={`Edit ${row.name}`}
                            >
                                <Edit />
                            </IconButton>
                        </Tooltip>
                    )}
                    {canDelete && row.acceptances_count === 0 && (
                        <Tooltip title="Delete Project">
                            <IconButton
                                onClick={() => setDeleting(row)}
                                size="small"
                                color="error"
                                aria-label={`Delete ${row.name}`}
                            >
                                <Delete />
                            </IconButton>
                        </Tooltip>
                    )}
                </Stack>
            ),
        },
    ];

    const pageReload = useCallback((page, filters, sort, pageSize) => {
        router.visit(route('projects.index'), {
            data: { page, filters, sort, pageSize },
            only: ['projects', 'requestInputs', 'status', 'success'],
            preserveState: true,
        });
    }, []);

    const handleDelete = () =>
        router.delete(route('projects.destroy', deleting.id), {
            onStart: () => setLoading(true),
            onFinish: () => {
                setLoading(false);
                setDeleting(null);
            },
        });

    return (
        <>
            <PageHeader
                title="Projects"
                subtitle="Acceptances of one referrer, invoiced together"
                actions={
                    canCreate && (
                        <Button
                            variant="contained"
                            startIcon={<Add />}
                            onClick={() => setForm({ project: null })}
                        >
                            New Project
                        </Button>
                    )
                }
            />
            <TableLayout
                defaultValues={requestInputs}
                columns={columns}
                data={projects}
                reload={pageReload}
                Filter={Filter}
                loading={loading}
                success={success}
                status={status}
                errors={errors}
            />
            {form && <ProjectForm project={form.project} onClose={() => setForm(null)} />}
            <DeleteForm
                title={deleting?.name}
                openDelete={Boolean(deleting)}
                loading={loading}
                agreeCB={handleDelete}
                disAgreeCB={() => setDeleting(null)}
            />
        </>
    );
};

Index.layout = (page) => (
    <AuthenticatedLayout
        auth={page.props.auth}
        breadcrumbs={[{ title: 'Projects', link: null, icon: null }]}
    >
        {page}
    </AuthenticatedLayout>
);

export default Index;
