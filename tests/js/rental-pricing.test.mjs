import assert from 'node:assert/strict';
import { lineTotal, rentalDays, unitPrice } from '../../assets/js/common/rental-pricing.js';

// Both the first and the last day count.
assert.equal(rentalDays('2026-05-08', '2026-05-08'), 1);
assert.equal(rentalDays('2026-05-08', '2026-05-10'), 3);
assert.equal(rentalDays('2026-12-31', '2027-01-31'), 32);
// The night the clocks change is still one day.
assert.equal(rentalDays('2026-03-28', '2026-03-30'), 3);
assert.equal(rentalDays('2026-10-24', '2026-10-26'), 3);
// Nothing to count until both days are known and in order.
assert.equal(rentalDays('', '2026-05-10'), null);
assert.equal(rentalDays('2026-05-10', ''), null);
assert.equal(rentalDays('2026-05-10', 'soon'), null);
assert.equal(rentalDays('2026-05-10', '2026-05-08'), null);

// The first day at the full price, every further day at the smaller one.
assert.equal(unitPrice(true, 80, 16, 1), 80);
assert.equal(unitPrice(true, 80, 16, 3), 112);
assert.equal(unitPrice(true, 12.5, 2.5, 4), 20);
// What is charged once ignores the days.
assert.equal(unitPrice(false, 0.5, 0, 9), 0.5);

assert.equal(lineTotal(2, 112, 0), 224);
assert.equal(lineTotal(2, 112, 10), 201.6);
assert.equal(lineTotal(100, 0.5, 0), 50);
// Rounded to cents.
assert.equal(lineTotal(3, 33.33, 0), 99.99);
assert.equal(lineTotal(1, 0.1 + 0.2, 0), 0.3);
assert.equal(lineTotal(7, 19.99, 15), 118.94);

console.log('rental-pricing: ok');
