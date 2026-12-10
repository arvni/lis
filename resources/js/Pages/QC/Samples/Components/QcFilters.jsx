import React, { useEffect, useState } from 'react';
import { Box, Button, IconButton, InputAdornment, MenuItem, TextField } from '@mui/material';
import { FilterAltOff, Search } from '@mui/icons-material';

/** Drops empty values, so the URL only carries filters that are set. */
export const activeFilters = (filters = {}) =>
    Object.fromEntries(
        Object.entries(filters).filter(
            ([, value]) => value !== null && value !== undefined && value !== '',
        ),
    );

/**
 * Filters for the Sample QC list. Section offers only the user's own sections ("All my sections"
 * also includes samples going to no section); sample types are those among the user's samples.
 * Selects and dates apply at once; the search applies on Enter or the search button.
 */
const QcFilters = ({ sections = [], sampleTypes = [], filters = {}, onApply }) => {
    const [search, setSearch] = useState(filters.search ?? '');

    useEffect(() => setSearch(filters.search ?? ''), [filters.search]);

    const apply = (changes) => onApply(activeFilters({ ...filters, ...changes }));
    const hasFilters = Object.keys(activeFilters(filters)).length > 0;

    return (
        <Box sx={{ display: 'flex', flexWrap: 'wrap', gap: 2, mb: 2, alignItems: 'center' }}>
            <TextField
                size="small"
                label="Search"
                placeholder="Barcode, patient name or ID"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                onKeyDown={(e) => e.key === 'Enter' && apply({ search: search.trim() })}
                sx={{ minWidth: 260 }}
                slotProps={{
                    input: {
                        endAdornment: (
                            <InputAdornment position="end">
                                <IconButton
                                    size="small"
                                    aria-label="Search samples"
                                    onClick={() => apply({ search: search.trim() })}
                                >
                                    <Search fontSize="small" />
                                </IconButton>
                            </InputAdornment>
                        ),
                    },
                }}
            />
            {sections.length > 0 && (
                <TextField
                    select
                    size="small"
                    label="Section"
                    value={filters.section_id ?? ''}
                    onChange={(e) => apply({ section_id: e.target.value })}
                    sx={{ minWidth: 200 }}
                >
                    <MenuItem value="">All my sections</MenuItem>
                    {sections.map((section) => (
                        <MenuItem key={section.id} value={section.id}>
                            {section.name}
                        </MenuItem>
                    ))}
                </TextField>
            )}
            {(sampleTypes.length > 0 || filters.sample_type_id) && (
                <TextField
                    select
                    size="small"
                    label="Sample Type"
                    value={
                        sampleTypes.some((t) => t.id === filters.sample_type_id)
                            ? filters.sample_type_id
                            : ''
                    }
                    onChange={(e) => apply({ sample_type_id: e.target.value })}
                    sx={{ minWidth: 180 }}
                >
                    <MenuItem value="">All types</MenuItem>
                    {sampleTypes.map((type) => (
                        <MenuItem key={type.id} value={type.id}>
                            {type.name}
                        </MenuItem>
                    ))}
                </TextField>
            )}
            <TextField
                size="small"
                type="date"
                label="Collected from"
                value={filters.collected_from ?? ''}
                onChange={(e) => apply({ collected_from: e.target.value })}
                slotProps={{
                    inputLabel: { shrink: true },
                    htmlInput: { max: filters.collected_to ?? undefined },
                }}
            />
            <TextField
                size="small"
                type="date"
                label="Collected to"
                value={filters.collected_to ?? ''}
                onChange={(e) => apply({ collected_to: e.target.value })}
                slotProps={{
                    inputLabel: { shrink: true },
                    htmlInput: { min: filters.collected_from ?? undefined },
                }}
            />
            {hasFilters && (
                <Button startIcon={<FilterAltOff />} onClick={() => onApply({})}>
                    Clear
                </Button>
            )}
        </Box>
    );
};

export default QcFilters;
