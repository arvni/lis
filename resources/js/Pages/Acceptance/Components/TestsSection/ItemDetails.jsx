import { Box, Collapse, IconButton, TableCell, TableRow, Tooltip, Typography } from '@mui/material';
import { Notes as NotesIcon } from '@mui/icons-material';

export const hasDetails = (details) => Boolean(details && String(details).trim());

// The button that opens an item's details row; rendered only when there is something to show.
export const DetailsToggle = ({ details, open, onToggle }) => {
    if (!hasDetails(details)) return null;

    return (
        <Tooltip title={open ? 'Hide details' : 'Show details'}>
            <IconButton
                size="small"
                onClick={onToggle}
                aria-label={open ? 'Hide details' : 'Show details'}
                aria-expanded={open}
                color={open ? 'primary' : 'default'}
            >
                <NotesIcon fontSize="small" />
            </IconButton>
        </Tooltip>
    );
};

// A row under the item that spans the given columns and holds its details text.
export const DetailsRow = ({ details, open, colSpan }) => {
    if (!hasDetails(details)) return null;

    return (
        <TableRow>
            <TableCell colSpan={colSpan} sx={{ py: 0, borderBottom: open ? undefined : 0 }}>
                <Collapse in={open} timeout="auto" unmountOnExit>
                    <Box
                        sx={{
                            my: 1,
                            px: 2,
                            py: 1,
                            borderLeft: '3px solid',
                            borderLeftColor: 'primary.light',
                            bgcolor: 'grey.50',
                            borderRadius: 1,
                        }}
                    >
                        <Typography variant="caption" color="text.secondary" fontWeight="medium">
                            Details
                        </Typography>
                        <Typography
                            variant="body2"
                            sx={{ whiteSpace: 'pre-wrap', wordBreak: 'break-word' }}
                        >
                            {details}
                        </Typography>
                    </Box>
                </Collapse>
            </TableCell>
        </TableRow>
    );
};
