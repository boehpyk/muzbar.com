/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Puts a picture into an article's text without leaving the page (article-body-images). It wraps the
 * article's form and the picture's form, whose `required` fields the browser has checked before `submit`.
 *
 * - **The answer is the page a person without JavaScript gets in a new tab**: a field with the finished
 *   Markdown, or one sentence of refusal. The server writes and escapes the Markdown and is not told who
 *   asks (ADR-0028); here it is only inserted, as text, never as HTML.
 * - **`execCommand('insertText')` is deprecated and used on purpose**: it is the only insertion that joins
 *   the browser's undo history. `setRangeText()`, the fallback, breaks Ctrl+Z for the whole text.
 * - **Trying again is always safe**, unlike a listing's photo: a lost answer leaves one unused file on the
 *   disk and changes no article. Nothing here retries by itself.
 */
const NOT_ADDED = 'No picture was added. Check your connection, that the file is at most 10 MB, and (in another tab) that you are still signed in.';

export default class extends Controller {
    static targets = ['text', 'status'];

    /** An untouched text gets the picture at its end; a textarea's cursor starts before the first word. */
    connect() {
        const text = this.textTarget;
        if (document.activeElement !== text) { // Loaded late: somebody may be writing already.
            text.setSelectionRange(text.value.length, text.value.length);
        }
    }

    async add(event) {
        event.preventDefault();
        if (this.sending) {
            return;
        }

        this.sending = true;
        this.statusTarget.textContent = 'Adding the picture…';
        const form = event.target;
        const page = await this.send(form);
        this.sending = false;

        const snippet = page?.querySelector('[data-article-picture-snippet]')?.value;
        if (snippet) {
            this.insert(snippet);
            form.reset();
            this.statusTarget.textContent = 'Picture added to the text.';
        } else {
            // Neither mark: the login page, a 413, a 500, or no answer at all.
            this.statusTarget.textContent = page?.querySelector('[data-article-picture-refusal]')?.textContent ?? NOT_ADDED;
        }
    }

    /** The answer page, or null when no whole answer came back. */
    async send(form) {
        try {
            const response = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { Accept: 'text/html' } });

            return new DOMParser().parseFromString(await response.text(), 'text/html');
        } catch {
            return null;
        }
    }

    /** At the cursor; a selection is kept and the snippet follows it. */
    insert(snippet) {
        const text = this.textTarget;
        const at = text.selectionEnd;

        text.focus();
        text.setSelectionRange(at, at);
        if (!document.execCommand('insertText', false, snippet)) {
            text.setRangeText(snippet, at, at, 'end');
            text.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }
}
