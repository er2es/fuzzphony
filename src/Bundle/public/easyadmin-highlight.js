/*
 * Marks the words a mistyped search was corrected to in an EasyAdmin list, the way EasyAdmin marks the typed ones.
 * The page has them only when a search was corrected: <span data-fuzzphony-words='["mouse"]' hidden>, without accents, in lower case.
 */
(() => {
    const letters = { ł: 'l', ø: 'o', đ: 'd', ð: 'd', ı: 'i', ß: 'ss', æ: 'ae', œ: 'oe', þ: 'th' };
    const plain = (word) => word.toLowerCase().normalize('NFD').replace(/\p{M}+/gu, '').replace(/[łøđðıßæœþ]/g, (letter) => letters[letter]);

    const markText = (node, words) => {
        const text = node.data;
        const pieces = [];
        let end = 0;
        for (const { 0: word, index } of text.matchAll(/[\p{L}\p{M}\p{N}]+/gu)) {
            if (words.has(plain(word))) {
                const mark = document.createElement('mark');
                mark.textContent = word;
                pieces.push(text.slice(end, index), mark);
                end = index + word.length;
            }
        }
        if (pieces.length > 0) {
            const whole = document.createElement('span'); // one item where the cell is a flex or grid container
            whole.append(...pieces, text.slice(end));
            node.replaceWith(whole);
        }
    };

    const markRows = () => {
        const words = new Set(JSON.parse(document.querySelector('[data-fuzzphony-words]')?.dataset.fuzzphonyWords ?? '[]'));
        if (words.size === 0) {
            return;
        }
        for (const cell of document.querySelectorAll('.datagrid [data-id] .searchable:not([data-fuzzphony-marked])')) {
            cell.dataset.fuzzphonyMarked = '';
            const texts = document.createTreeWalker(cell, NodeFilter.SHOW_TEXT);
            const nodes = [];
            while (texts.nextNode()) {
                if (!texts.currentNode.parentElement.closest('mark, script, style, textarea, select')) {
                    nodes.push(texts.currentNode);
                }
            }
            nodes.forEach((node) => markText(node, words));
        }
    };

    // after EasyAdmin's own script, which marks the typed words at the same moment
    document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', markRows) : markRows();
    document.addEventListener('turbo:load', markRows);
    document.addEventListener('ea.index.rows-added', markRows);
})();
