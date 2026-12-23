/**
 * The key a new row of a form collection must get: one past the highest key already in use.
 *
 * A form shown again keeps the keys it was submitted with, so after a row was removed they
 * have gaps (0, 2). Counting the rows would hand out 2 again, and on submit the new row would
 * replace the existing one without any notice.
 *
 * @param {Iterable<string>} names     name attributes of the fields currently in the collection
 * @param {string|undefined} prototype the collection's prototype HTML
 * @param {string} marker              placeholder the prototype uses for the key
 * @param {number} rowCount            number of rows shown, the lowest key a new row may get
 */
export function nextCollectionIndex(names, prototype, marker = '__name__', rowCount = 0) {
    const sample = prototype?.match(/name="([^"]*)"/)?.[1] ?? '';
    if (!sample.includes(marker)) {
        return rowCount;
    }
    const prefix = sample.slice(0, sample.indexOf(marker));
    let next = rowCount;
    for (const name of names) {
        if (!name.startsWith(prefix)) {
            continue;
        }
        const index = Number.parseInt(name.slice(prefix.length), 10);
        if (Number.isInteger(index) && index >= next) {
            next = index + 1;
        }
    }
    return next;
}
