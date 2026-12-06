import { useEffect, useRef, useState } from 'react';
import { emptyLine, toPayloadLine } from './helpers';

/**
 * Line state shared by the Add and Edit transaction pages: the editable line
 * objects (with their selected item/unit/lot/location), kept in step with the
 * form's `lines` payload, plus barcode scanning and the lot picker.
 */
export default function useLineItems({ initialLines, setData, isEntry }) {
    const [lineItems, setLineItems] = useState(initialLines);
    const [lotPickerLine, setLotPickerLine] = useState(null);

    // The form payload follows the line state. Pickers may report changes
    // several at a time (on load, say), so every update starts from the latest
    // state rather than the copy this render saw.
    const isFirstRender = useRef(true);
    useEffect(() => {
        if (isFirstRender.current) {
            isFirstRender.current = false;
            return;
        }
        setData('lines', lineItems.map(toPayloadLine));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [lineItems]);

    const patchLine = (idx, patch) =>
        setLineItems((current) =>
            current.map((l, i) =>
                i === idx ? { ...l, ...(typeof patch === 'function' ? patch(l) : patch) } : l,
            ),
        );

    const addLine = () => setLineItems((current) => [...current, emptyLine()]);
    const removeLine = (idx) => setLineItems((current) => current.filter((_, i) => i !== idx));
    const updateLine = (idx, field, value) => patchLine(idx, { [field]: value });

    const setLineItem = (idx, item) =>
        patchLine(idx, { _item: item, item_id: item?.id ?? null, _unit: null, unit_id: null });

    const setLineUnit = (idx, unit) => patchLine(idx, { _unit: unit, unit_id: unit?.id ?? null });

    // Picking an expired lot flags the line, and carries the lot's expiry across
    // so a return books the goods back in still expired rather than as good stock.
    const setLineLot = (idx, lot) =>
        patchLine(idx, (l) => ({
            _lot: lot,
            lot_number: lot?.lot_number ?? '',
            brand: lot?.brand ?? '',
            expiry_date: lot?.expiry_date ?? l.expiry_date,
            is_expired: lot ? !!lot.is_expired : l.is_expired,
        }));

    const setLineLocation = (idx, location) =>
        patchLine(idx, { _location: location, store_location_id: location?.id ?? null });

    const handleBarcodeFound = (idx, scanData) => {
        const item = scanData.item ?? null;
        const unit = scanData.unit ?? null;
        const lots = scanData.lots ?? [];
        const identified = (l) => ({
            _item: item,
            _unit: unit,
            item_id: item?.id ?? null,
            unit_id: unit?.id ?? null,
            barcode: scanData.barcode ?? l.barcode,
        });

        if (isEntry) {
            // Entry: lock item/unit, prefill lot details if available but keep them editable
            const hint = lots.length === 1 ? lots[0] : null;
            patchLine(idx, (l) => ({
                ...identified(l),
                _barcode_locked: true,
                lot_number: hint?.lot_number ?? '',
                brand: hint?.brand ?? '',
                expiry_date: hint?.expiry_date ?? '',
            }));
            return;
        }

        if (lots.length === 1) {
            const lot = lots[0];
            patchLine(idx, (l) => ({
                ...identified(l),
                _barcode_locked: true,
                _lot: lot,
                lot_number: lot.lot_number ?? '',
                brand: lot.brand ?? '',
                expiry_date: lot.expiry_date ?? '',
                is_expired: !!lot.is_expired,
            }));
            return;
        }

        if (lots.length > 1) {
            // Multiple lots — keep them and open the picker
            patchLine(idx, (l) => ({
                ...identified(l),
                _barcode_locked: false,
                _lot: null,
                _lots_from_scan: lots,
                lot_number: '',
                brand: '',
                expiry_date: '',
            }));
            setLotPickerLine(idx);
            return;
        }

        // No active lots — item identified but no stock; lock item only
        patchLine(idx, (l) => ({ ...identified(l), _barcode_locked: true }));
    };

    const handleBarcodeNotFound = (idx, barcode) =>
        patchLine(idx, { barcode, _barcode_locked: false });

    // Keeps the line's id: on an approved transaction, losing it would turn a
    // correction into deleting the line and booking a new one.
    const unlockLine = (idx) =>
        patchLine(idx, (l) => ({ ...emptyLine(), id: l.id, barcode: l.barcode }));

    const handleLotPicked = (lot) => {
        if (lotPickerLine === null) return;
        patchLine(lotPickerLine, {
            _barcode_locked: true,
            _lot: lot,
            lot_number: lot.lot_number ?? '',
            brand: lot.brand ?? '',
            expiry_date: lot.expiry_date ?? '',
            is_expired: !!lot.is_expired,
        });
        setLotPickerLine(null);
    };

    return {
        lineItems,
        addLine,
        removeLine,
        updateLine,
        setLineItem,
        setLineUnit,
        setLineLot,
        setLineLocation,
        handleBarcodeFound,
        handleBarcodeNotFound,
        unlockLine,
        lotPickerLine,
        setLotPickerLine,
        handleLotPicked,
    };
}
