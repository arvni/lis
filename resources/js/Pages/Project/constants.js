export const PROJECT_STATUS_COLORS = { open: 'success', closed: 'default', cancelled: 'error' };

const INVOICE_STATUS_COLORS = {
    Waiting: 'warning',
    Paid: 'success',
    'Credit Paid': 'warning',
    'Partially Paid': 'info',
    Canceled: 'error',
};

export const invoiceStatusColor = (status) => INVOICE_STATUS_COLORS[status] ?? 'default';

// Omani rial has three decimals.
export const formatMoney = (value) =>
    value === null || value === undefined
        ? '—'
        : Number(value).toLocaleString('en-US', {
              minimumFractionDigits: 3,
              maximumFractionDigits: 3,
          });

export const formatDay = (value) =>
    value
        ? new Date(value).toLocaleDateString('en-GB', {
              day: '2-digit',
              month: 'short',
              year: 'numeric',
          })
        : '—';

// Mirrors the server's rules for what may go on an invoice.
export const canBeInvoiced = (acceptance) =>
    !acceptance.invoice_id && !['Canceled', 'pending'].includes(acceptance.status);
