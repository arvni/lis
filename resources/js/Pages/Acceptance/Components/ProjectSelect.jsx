import PropTypes from 'prop-types';
import SelectSearch from '@/Components/SelectSearch';

/** Open projects of the chosen referrer. Keyed by referrer so another one loads its own list. */
const ProjectSelect = ({ referrerId, value, onChange, error }) => (
    <SelectSearch
        key={referrerId}
        name="project"
        label="Project"
        value={value}
        url={route('api.projects.list')}
        defaultData={{ referrer_id: referrerId }}
        onChange={(e) => onChange(e.target.value)}
        error={Boolean(error)}
        helperText={
            error || 'Optional: invoiced together with the rest of the project and not timed by TAT'
        }
        fullWidth
    />
);

ProjectSelect.propTypes = {
    referrerId: PropTypes.oneOfType([PropTypes.number, PropTypes.string]).isRequired,
    value: PropTypes.object,
    onChange: PropTypes.func.isRequired,
    error: PropTypes.string,
};

export default ProjectSelect;
