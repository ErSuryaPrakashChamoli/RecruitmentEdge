/*
 * Writes a name as App\Services\NameCase keeps it, when its field is left: people and places with a capital on every word
 * and the rest small, companies and job titles with a capital only where a word has none (TCS stays TCS).
 */

const smallWords = ['a', 'an', 'and', 'at', 'by', 'for', 'in', 'of', 'on', 'or', 'the', 'to'];
const squish = (text) => text.trim().replace(/\s+/gu, ' ');
const capital = (_, before, letter) => before + letter.toUpperCase();

export const nameCase = {
    person: (text) => squish(text).toLowerCase().replace(/(^|[^\p{L}\p{M}\p{N}])(\p{L})/gu, capital),
    words: (text) => squish(text).split(' ').map((word, place) => (
        /\p{Lu}|\p{L}[.@]\p{L}{2}/u.test(word) || (place > 0 && smallWords.includes(word)) ? word : word.replace(/(^[^\p{L}\p{N}]*|\/)(\p{L})/gu, capital)
    )).join(' '),
};
