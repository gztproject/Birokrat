/**
 * Prices of a rental, as App\Entity\Rental\RentalPricing works them out on the server:
 * the first day at the full daily price, every further day at a smaller one.
 */

/** Days from the first to the last day, both counted; null until both are known and in order. */
export function rentalDays(fromIso, toIso) {
    if (!fromIso || !toIso) {
        return null;
    }
    const from = new Date(`${fromIso}T00:00:00`);
    const to = new Date(`${toIso}T00:00:00`);
    if (Number.isNaN(from.getTime()) || Number.isNaN(to.getTime()) || to < from) {
        return null;
    }

    return Math.round((to - from) / 86400000) + 1;
}

/** Price of one unit for the whole rental. */
export function unitPrice(perDay, firstDay, extraDay, days) {
    if (!perDay) {
        return firstDay;
    }

    return firstDay + Math.max(0, days - 1) * extraDay;
}

/** discount is in percent. */
export function lineTotal(quantity, price, discount) {
    return Math.round(quantity * price * (1 - discount / 100) * 100) / 100;
}
