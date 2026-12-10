import { Accordion, AccordionDetails, Box, Chip, Link as MuiLink } from '@mui/material';
import AccordionSummary from '@mui/material/AccordionSummary';
import Button from '@mui/material/Button';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableHead from '@mui/material/TableHead';
import TableRow from '@mui/material/TableRow';
import Typography from '@mui/material/Typography';
import { ExpandMore as ExpandMoreIcon, OpenInNew, Science } from '@mui/icons-material';
import { Link } from '@inertiajs/react';
import SectionTitle from './SectionTitle';

const formatDate = (value) => (value ? new Date(value).toLocaleString() : '—');

/**
 * The acceptance's samples. Barcodes open the Samples list filtered to that barcode, for users
 * who may list samples; everyone who can see the acceptance sees the list itself.
 */
const SamplesSection = ({
    acceptanceId,
    samples = [],
    canListSamples = false,
    expanded,
    onChange,
}) => (
    <Accordion
        expanded={expanded}
        onChange={onChange}
        sx={{
            mt: 2,
            borderRadius: 1,
            '&:before': { display: 'none' },
            boxShadow: '0 2px 8px rgba(0,0,0,0.08)',
        }}
    >
        <AccordionSummary
            expandIcon={<ExpandMoreIcon />}
            aria-controls="samples-information"
            id="samples"
            sx={{ backgroundColor: 'background.paper', borderRadius: '8px 8px 0 0' }}
        >
            <SectionTitle icon={Science} title={`Samples (${samples.length})`} />
        </AccordionSummary>
        <AccordionDetails sx={{ backgroundColor: 'background.default', p: 3 }}>
            {samples.length === 0 ? (
                <Typography variant="body2" color="text.secondary">
                    No samples collected yet.
                </Typography>
            ) : (
                <>
                    {canListSamples && (
                        <Box sx={{ display: 'flex', justifyContent: 'flex-end', mb: 1 }}>
                            <Button
                                size="small"
                                startIcon={<OpenInNew />}
                                component={Link}
                                href={route('samples.index', {
                                    filters: { acceptance_id: acceptanceId },
                                })}
                            >
                                Open in Samples
                            </Button>
                        </Box>
                    )}
                    <Table size="small">
                        <TableHead>
                            <TableRow>
                                <TableCell>Barcode</TableCell>
                                <TableCell>Sample Type</TableCell>
                                <TableCell>Status</TableCell>
                                <TableCell>Collected</TableCell>
                                <TableCell>Received</TableCell>
                            </TableRow>
                        </TableHead>
                        <TableBody>
                            {samples.map((sample) => (
                                <TableRow key={sample.id}>
                                    <TableCell>
                                        {canListSamples ? (
                                            <MuiLink
                                                component={Link}
                                                href={route('samples.index', {
                                                    filters: { search: sample.barcode },
                                                })}
                                            >
                                                {sample.barcode}
                                            </MuiLink>
                                        ) : (
                                            sample.barcode
                                        )}
                                    </TableCell>
                                    <TableCell>{sample.sample_type ?? '—'}</TableCell>
                                    <TableCell>
                                        {sample.status ? (
                                            <Chip size="small" label={sample.status} />
                                        ) : (
                                            '—'
                                        )}
                                    </TableCell>
                                    <TableCell>{formatDate(sample.collection_date)}</TableCell>
                                    <TableCell>{formatDate(sample.received_at)}</TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </>
            )}
        </AccordionDetails>
    </Accordion>
);

export default SamplesSection;
