export const USES_EXISTING_LOTS = ['EXPORT', 'RETURN', 'EXPIRED_REMOVAL', 'TRANSFER'];

export const emptyLine = () => ({
    _item: null,
    _unit: null,
    _location: null,
    _lot: null,
    _barcode_locked: false,
    _lots_from_scan: [],
    item_id: null,
    unit_id: null,
    quantity: '',
    barcode: '',
    lot_number: '',
    brand: '',
    cat_no: '',
    expiry_date: '',
    is_expired: false,
    unit_price: '',
    store_location_id: null,
    notes: '',
});

export const toPayloadLine = ({
    _item,
    _unit,
    _location,
    _lot,
    _barcode_locked,
    _lots_from_scan,
    _cost_per_base,
    _conversion,
    ...rest
}) => rest;

const positive = (value) => (Number(value) > 0 ? Number(value) : null);

/**
 * Price of one entered unit (a box, say) on a line. An entry carries the price
 * it was bought at. Outgoing stock is priced from the lots it draws on: what
 * was charged when it was approved, or else the cost of the lot picked.
 */
export const lineUnitPrice = (line, isEntry) => {
    if (isEntry) {
        return line.unit_price === '' || line.unit_price == null ? null : Number(line.unit_price);
    }

    const perBase = positive(line._lot?.unit_price_base) ?? positive(line._cost_per_base);
    const conversion = positive(line._unit?.conversion_to_base) ?? positive(line._conversion) ?? 1;

    return perBase === null ? null : perBase * conversion;
};

export const lineAmount = (line, isEntry) => {
    const price = lineUnitPrice(line, isEntry);

    return price === null ? null : price * (Number(line.quantity) || 0);
};

const lineFromSource = (line) => ({
    _item: line.item ?? null,
    _unit: line.unit ?? null,
    _location: null,
    _lot: null,
    _barcode_locked: false,
    _lots_from_scan: [],
    item_id: line.item_id,
    unit_id: line.unit_id,
    quantity: line.quantity ?? '',
    barcode: '',
    lot_number: line.lot_number ?? '',
    brand: line.brand ?? '',
    cat_no: line.cat_no ?? '',
    expiry_date: line.expiry_date ?? '',
    is_expired: !!line.is_expired,
    unit_price: line.unit_price ?? '',
    store_location_id: null,
    notes: line.notes ?? '',
});

export const linesFromSource = (lines) => (lines ?? []).map(lineFromSource);

export const payloadFromSource = (line) => toPayloadLine(lineFromSource(line));

// Build a line state object from an existing transaction line (loaded from server, for Edit)
export const lineFromExisting = (line) => ({
    // Kept so an approved edit can find the lots this line booked in.
    id: line.id,
    _item: line.item ?? null,
    _unit: line.unit ?? null,
    _location: line.location ?? null,
    _lot: line.lot_number
        ? {
              lot_number: line.lot_number,
              brand: line.brand ?? null,
              expiry_date: line.expiry_date ?? null,
              is_expired: !!line.is_expired,
          }
        : null,
    _barcode_locked: false,
    _lots_from_scan: [],
    item_id: line.item_id,
    unit_id: line.unit_id,
    quantity: line.quantity,
    barcode: line.barcode ?? '',
    lot_number: line.lot_number ?? '',
    brand: line.brand ?? '',
    cat_no: line.cat_no ?? '',
    expiry_date: line.expiry_date ?? '',
    is_expired: !!line.is_expired,
    unit_price: line.unit_price ?? '',
    store_location_id: line.store_location_id ?? null,
    notes: line.notes ?? '',
    // An approved outgoing line knows what its stock cost, and how many base
    // units one of its units holds (the saved unit has no conversion on it).
    _cost_per_base:
        Number(line.total_price) > 0 && Number(line.quantity_base_units) > 0
            ? Number(line.total_price) / Number(line.quantity_base_units)
            : null,
    _conversion:
        Number(line.quantity) > 0 && Number(line.quantity_base_units) > 0
            ? Number(line.quantity_base_units) / Number(line.quantity)
            : null,
});
