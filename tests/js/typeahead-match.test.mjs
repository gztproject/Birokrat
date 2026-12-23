import assert from 'node:assert/strict';
import { foldText, rankMatches } from '../../assets/js/common/typeahead-match.js';

const labels = [
    '1000 Ljubljana',
    '1001 Ljubljana - P.P.',
    '1210 Ljubljana - Šentvid',
    '1410 Zagorje ob Savi',
    '4000 Kranj',
    '4220 Škofja Loka',
    '4280 Kranjska Gora',
    '5000 Nova Gorica',
    '8000 Novo mesto',
];
const folded = labels.map(foldText);
const find = (query) => rankMatches(folded, query).map((match) => labels[match.index]);

// Folding keeps one character per character, so match positions fit the label that is shown.
assert.equal(foldText('Škofja Loka'), 'skofja loka');
assert.equal(foldText('Šentvid Čatež Žiri Đakovo'), 'sentvid catez ziri dakovo');
assert.equal(foldText('S\u030Ckofja'), 'skofja');
for (const label of labels) {
    assert.equal(foldText(label).length, label.normalize('NFC').length);
}

// Nothing typed: the whole list, in its own order.
assert.deepEqual(find(''), labels);
assert.deepEqual(find('   '), labels);

// A code, or part of one: the codes that start with it come first.
assert.deepEqual(find('1000'), ['1000 Ljubljana']);
assert.deepEqual(find('10'), ['1000 Ljubljana', '1001 Ljubljana - P.P.', '1210 Ljubljana - Šentvid', '1410 Zagorje ob Savi']);
assert.deepEqual(find('422'), ['4220 Škofja Loka']);

// A name, without its diacritics and in any letter case.
assert.deepEqual(find('skof'), ['4220 Škofja Loka']);
assert.deepEqual(find('ŠKOF'), ['4220 Škofja Loka']);
assert.deepEqual(find('sentvid'), ['1210 Ljubljana - Šentvid']);
assert.deepEqual(find('kranj'), ['4000 Kranj', '4280 Kranjska Gora']);

// A word that starts a word comes before one found inside a word.
assert.deepEqual(find('gor'), ['4280 Kranjska Gora', '5000 Nova Gorica', '1410 Zagorje ob Savi']);

// Several words, in any order; every one has to be there.
assert.deepEqual(find('nov gor'), ['5000 Nova Gorica']);
assert.deepEqual(find('gorica nova'), ['5000 Nova Gorica']);
assert.deepEqual(find('5000 nova'), ['5000 Nova Gorica']);
assert.deepEqual(find('nova mesto'), []);
assert.deepEqual(find('xyz'), []);

// The label that is exactly what was typed wins over one that merely starts with it.
assert.equal(rankMatches(['kranjska gora', 'kranj'], 'kranj')[0].index, 1);

// The matched parts, for highlighting.
assert.deepEqual(rankMatches(folded, 'skof'), [{ index: 5, ranges: [[5, 9]] }]);
assert.deepEqual(rankMatches(folded, 'gorica nova'), [{ index: 7, ranges: [[5, 9], [10, 16]] }]);
assert.deepEqual(rankMatches(['ljubljana'], 'ljub ljubljana'), [{ index: 0, ranges: [[0, 9]] }]);

console.log('typeahead-match: ok');
