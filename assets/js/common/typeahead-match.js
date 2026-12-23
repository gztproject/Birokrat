/**
 * Matching for a search-as-you-type field over a fixed list of labels such as "1000 Ljubljana".
 */

// Letters that Unicode does not decompose into a base letter and an accent.
const UNDECOMPOSED = { đ: 'd', Đ: 'd', ł: 'l', Ł: 'l', ø: 'o', Ø: 'o', ß: 's' };

/**
 * Lower-cases the text and drops its diacritics, so "skofja" finds "Škofja Loka".
 * The result has one character for each character of the text in NFC form, so match positions carry over to it.
 */
export function foldText(text) {
    const composed = String(text).normalize('NFC');
    let folded = '';
    for (let at = 0; at < composed.length; at++) {
        const char = composed[at];
        const plain = (UNDECOMPOSED[char] ?? char.normalize('NFD').replace(/[\u0300-\u036f]/g, '')).toLowerCase();
        folded += plain.length === 1 ? plain : char;
    }
    return folded;
}

function startsWord(text, at) {
    return at === 0 || !/[\p{L}\p{N}]/u.test(text[at - 1]);
}

/** Where the word is in the text: at the start of a word if it is at one anywhere, otherwise its first occurrence. */
function findWord(text, word) {
    let first = -1;
    for (let at = text.indexOf(word); at !== -1; at = text.indexOf(word, at + 1)) {
        if (startsWord(text, at)) {
            return { at, startsWord: true };
        }
        if (first === -1) {
            first = at;
        }
    }
    return first === -1 ? null : { at: first, startsWord: false };
}

function mergeRanges(ranges) {
    const merged = [];
    for (const [start, end] of [...ranges].sort((a, b) => a[0] - b[0])) {
        const last = merged[merged.length - 1];
        if (last && start <= last[1]) {
            last[1] = Math.max(last[1], end);
        } else {
            merged.push([start, end]);
        }
    }
    return merged;
}

/**
 * The labels that contain every word of the query, best first: a label that is the query, one that starts
 * with it, one where each word of the query starts a word, then the rest. Equal matches keep the list's order.
 *
 * @param {string[]} foldedLabels labels already passed through foldText()
 * @param {string} query what the user typed
 * @returns {{index: number, ranges: number[][]}[]} positions in the list, each with the [start, end) parts that matched
 */
export function rankMatches(foldedLabels, query) {
    const words = foldText(query).split(/\s+/).filter(Boolean);
    if (words.length === 0) {
        return foldedLabels.map((label, index) => ({ index, ranges: [] }));
    }
    const whole = words.join(' ');
    const matches = [];
    foldedLabels.forEach((label, index) => {
        const ranges = [];
        let everyWordStartsOne = true;
        for (const word of words) {
            const found = findWord(label, word);
            if (!found) {
                return;
            }
            everyWordStartsOne = everyWordStartsOne && found.startsWord;
            ranges.push([found.at, found.at + word.length]);
        }
        let rank = 3;
        if (label === whole) {
            rank = 0;
        } else if (label.startsWith(whole)) {
            rank = 1;
        } else if (everyWordStartsOne) {
            rank = 2;
        }
        matches.push({ index, rank, ranges: mergeRanges(ranges) });
    });
    return matches
        .sort((a, b) => a.rank - b.rank || a.index - b.index)
        .map(({ index, ranges }) => ({ index, ranges }));
}
