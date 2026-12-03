/**
 * The memo's rich-text editor (components/ui/rich-text), without a library: a contenteditable area driven by
 * the browser's own editing commands, in the same spirit as the signature pad. What it produces is only ever
 * a suggestion: App\Support\RichText::clean() decides on the server what is stored and printed.
 */
const KEEP = ['P', 'H3', 'H4', 'UL', 'OL', 'LI', 'STRONG', 'EM', 'U', 'BR', 'TABLE', 'THEAD', 'TBODY', 'TR', 'TH', 'TD', 'BLOCKQUOTE'];
const RENAME = { B: 'strong', I: 'em', H1: 'h3', H2: 'h3', H5: 'h4', H6: 'h4' };
const DROP = ['SCRIPT', 'STYLE', 'IFRAME', 'OBJECT', 'EMBED', 'SVG', 'NOSCRIPT', 'TEMPLATE', 'HEAD', 'TITLE', 'META', 'LINK'];
const BLOCKS = ['P', 'DIV', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'UL', 'OL', 'LI', 'TABLE', 'TBODY', 'THEAD', 'TR', 'TH', 'TD', 'BLOCKQUOTE'];

const escapeHtml = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

/** Pasted markup reduced to the tags the memo keeps (the server cleans it again). */
function tidy(node) {
    if (node.nodeType === Node.TEXT_NODE) return escapeHtml(node.nodeValue);
    if (node.nodeType !== Node.ELEMENT_NODE) return '';
    if (DROP.includes(node.nodeName)) return '';

    let name = node.nodeName;
    const inner = () => Array.from(node.childNodes).map(tidy).join('');
    if (name === 'DIV') {
        const holdsBlocks = Array.from(node.children).some((c) => BLOCKS.includes(c.nodeName));
        if (holdsBlocks) return inner();
        name = 'P';
    }
    const tag = RENAME[name] || name.toLowerCase();
    if (! KEEP.includes(tag.toUpperCase())) return inner();
    if (tag === 'br') return '<br>';

    const align = (node.style && node.style.textAlign) || '';
    const style = ['left', 'center', 'right', 'justify'].includes(align) ? ` style="text-align: ${align}"` : '';

    return `<${tag}${style}>${inner()}</${tag}>`;
}

/** Text saved before the editor existed is plain: blank lines separate paragraphs. */
function asHtml(value) {
    value = value || '';
    if (/<\/?(p|br|ul|ol|li|strong|em|u|b|i|h[1-6]|table|tr|td|th|div|span|blockquote)\b[^>]*>/i.test(value)) return value;
    return value.trim() === '' ? '' : value.split(/\n{2,}/).map((p) => `<p>${escapeHtml(p.trim()).replace(/\n/g, '<br>')}</p>`).join('');
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('richText', (model) => ({
        model,
        empty: true,
        inTable: false,
        tableOpen: false,
        rows: 3,
        cols: 3,
        heading: false,
        restored: false,
        server: '',

        init() {
            try { document.execCommand('defaultParagraphSeparator', false, 'p'); } catch (e) { /* older browsers */ }
            this.server = this.$wire.$get(this.model) || '';
            this.load(this.server);
            this.restore();
            window.addEventListener('memo-saved', () => this.forget());
            // The server changed it (a budget line filled the purpose, a draft was reloaded): show it.
            this.$wire.$watch(this.model, (v) => {
                if (document.activeElement !== this.$refs.editor && this.clean() !== (v || '')) this.load(v);
            });
        },

        /**
         * What was typed but not saved yet is kept in this browser as it is typed, so a reload, a closed tab or a
         * dropped connection no longer loses it (3 Dec 2026). It is put back on the next visit unless the saved text
         * is what was typed; "Discard" returns to the saved text. Cleared once the memo is saved.
         */
        storeKey() {
            return `oceo.rt.${location.pathname}.${this.model}`;
        },

        remember(value) {
            try {
                if (value === this.server) localStorage.removeItem(this.storeKey());
                else localStorage.setItem(this.storeKey(), JSON.stringify({ value, at: Date.now() }));
            } catch (e) { /* storage full or blocked: typing still works */ }
        },

        forget() {
            this.server = this.clean();
            try { localStorage.removeItem(this.storeKey()); } catch (e) { /* ignore */ }
            this.restored = false;
        },

        restore() {
            try {
                const kept = JSON.parse(localStorage.getItem(this.storeKey()) || 'null');
                if (! kept || typeof kept.value !== 'string' || Date.now() - kept.at > 14 * 864e5 || kept.value === this.server) {
                    if (kept) localStorage.removeItem(this.storeKey());
                    return;
                }
                this.load(kept.value);
                this.$wire.$set(this.model, this.clean(), false);
                this.restored = true;
            } catch (e) { /* unreadable: ignore */ }
        },

        discard() {
            this.load(this.server);
            this.$wire.$set(this.model, this.server, false);
            try { localStorage.removeItem(this.storeKey()); } catch (e) { /* ignore */ }
            this.restored = false;
        },

        load(v) {
            this.$refs.editor.innerHTML = asHtml(v);
            this.refresh();
        },

        /** What the editor holds, '' when nothing visible has been written. */
        clean() {
            const ed = this.$refs.editor;
            const visible = ed.textContent.replace(/ /g, ' ').trim() !== '' || ed.querySelector('table');
            return visible ? ed.innerHTML : '';
        },

        refresh() {
            this.empty = this.clean() === '';
            const sel = window.getSelection();
            const node = sel && sel.anchorNode ? (sel.anchorNode.nodeType === 3 ? sel.anchorNode.parentNode : sel.anchorNode) : null;
            this.inTable = !! (node && this.$refs.editor.contains(node) && node.closest && node.closest('table'));
            this.heading = !! (node && this.$refs.editor.contains(node) && node.closest && node.closest('h3'));
        },

        sync() {
            this.refresh();
            // Deferred: it travels with the next action (Save), as the signature pad's drawing does.
            const value = this.clean();
            this.$wire.$set(this.model, value, false);
            this.remember(value);
        },

        run(command, arg = null) {
            this.$refs.editor.focus();
            document.execCommand(command, false, arg);
            this.sync();
        },

        toggleHeading() {
            this.run('formatBlock', this.heading ? 'p' : 'h3');
        },

        paste(e) {
            const html = e.clipboardData && e.clipboardData.getData('text/html');
            e.preventDefault();
            if (html) {
                const doc = new DOMParser().parseFromString(html, 'text/html');
                document.execCommand('insertHTML', false, Array.from(doc.body.childNodes).map(tidy).join(''));
            } else {
                const text = (e.clipboardData && e.clipboardData.getData('text/plain')) || '';
                document.execCommand('insertHTML', false, text.split(/\n{2,}/).map((p) => `<p>${escapeHtml(p).replace(/\n/g, '<br>')}</p>`).join(''));
            }
            this.sync();
        },

        insertTable() {
            const rows = Math.min(Math.max(parseInt(this.rows) || 2, 1), 20);
            const cols = Math.min(Math.max(parseInt(this.cols) || 2, 1), 8);
            const cell = (tag) => `<${tag}><br></${tag}>`;
            const head = `<thead><tr>${cell('th').repeat(cols)}</tr></thead>`;
            const body = `<tbody>${`<tr>${cell('td').repeat(cols)}</tr>`.repeat(Math.max(rows - 1, 1))}</tbody>`;
            this.tableOpen = false;
            this.run('insertHTML', `<table>${head}${body}</table><p><br></p>`);
        },

        currentCell() {
            const sel = window.getSelection();
            const node = sel && sel.anchorNode ? (sel.anchorNode.nodeType === 3 ? sel.anchorNode.parentNode : sel.anchorNode) : null;
            return node && node.closest ? node.closest('td, th') : null;
        },

        addRow() {
            const cell = this.currentCell();
            if (! cell) return;
            const row = cell.parentNode;
            const copy = row.cloneNode(true);
            copy.querySelectorAll('td, th').forEach((c) => { c.innerHTML = '<br>'; });
            row.parentNode.insertBefore(copy, row.nextSibling);
            this.sync();
        },

        addColumn() {
            const cell = this.currentCell();
            if (! cell) return;
            const index = Array.from(cell.parentNode.children).indexOf(cell);
            cell.closest('table').querySelectorAll('tr').forEach((tr) => {
                const ref = tr.children[index];
                const copy = document.createElement(ref ? ref.nodeName : 'td');
                copy.innerHTML = '<br>';
                tr.insertBefore(copy, ref ? ref.nextSibling : null);
            });
            this.sync();
        },

        deleteTable() {
            const cell = this.currentCell();
            if (! cell) return;
            cell.closest('table').remove();
            this.sync();
        },
    }));
});
