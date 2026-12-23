import assert from 'node:assert/strict';
import { nextCollectionIndex } from '../../assets/js/common/collection-index.js';

const prototype = '<input type="text" id="invoice_invoiceItemCommands___name___code" name="invoice[invoiceItemCommands][__name__][code]">';
const names = (...keys) => keys.flatMap((key) => [
    `invoice[invoiceItemCommands][${key}][code]`,
    `invoice[invoiceItemCommands][${key}][price]`,
]);

// A fresh form: keys are 0..n-1, so the next key is the row count.
assert.equal(nextCollectionIndex(names(0, 1, 2), prototype, '__name__', 3), 3);
assert.equal(nextCollectionIndex([], prototype, '__name__', 0), 0);

// A form shown again after the middle row was removed keeps keys 0 and 2.
// The row count (2) is taken; the new row must not reuse it.
assert.equal(nextCollectionIndex(names(0, 2), prototype, '__name__', 2), 3);
assert.equal(nextCollectionIndex(names(0, 10), prototype, '__name__', 2), 11);
// Keys compare as numbers, not as text.
assert.equal(nextCollectionIndex(names(9, 10), prototype, '__name__', 2), 11);

// Fields of other parts of the form do not count.
assert.equal(nextCollectionIndex(['invoice[discount]', 'invoice[number]', ...names(0)], prototype, '__name__', 1), 1);

// Without a usable prototype there is nothing to compare with: fall back to the row count.
assert.equal(nextCollectionIndex(names(0, 2), undefined, '__name__', 2), 2);
assert.equal(nextCollectionIndex(names(0, 2), '<input name="plain">', '__name__', 2), 2);

// A custom placeholder, and a prototype whose first field is not the first one shown.
const partner = '<input type="hidden" name="partner[emails][__email__][id]"><input name="partner[emails][__email__][address]">';
assert.equal(nextCollectionIndex(['partner[emails][1][id]', 'partner[emails][1][address]'], partner, '__email__', 1), 2);

console.log('collection-index: ok');
