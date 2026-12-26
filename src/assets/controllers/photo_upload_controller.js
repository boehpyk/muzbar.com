/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Several photos at once (multi-file-upload): the chosen files go through the page's own upload form,
 * one request each, one after the other. Generic: it knows no context, route or field name.
 *
 * - **The answer is the edit page itself.** The upload route answers 303 and `fetch` follows it, so one
 *   response brings the flash about this file, the stored photos, a fresh token, and whether there is
 *   still room (an upload form is there or it is not). The server is not told who asks (ADR-0028).
 *   Never `redirect: 'manual'`: the flashes would pile up for the next page.
 * - **No retry.** An upload is not idempotent: after a lost answer the photo may be stored already. The
 *   file is reported as not confirmed and the batch stops. (The browser itself may resend a POST whose
 *   connection died; nothing here can prevent that.)
 * - **`multiple` is set here, not in the HTML**: without this script PHP would keep only the last file.
 * - Names and sentences are written as text, never as HTML: a file name is untrusted.
 * - ponytail: the daily limit does not stop the batch, so at most 9 more files are sent only to be
 *   refused. Stopping needs a machine-readable mark in both controllers; add it if it bothers somebody.
 */
/** `MediaStore::MAX_BYTES`. Above nginx's own limit a file would look like a dead network. */
const MAX_BYTES = 10 * 1024 * 1024;

/** The browser's own "leave this page?" dialog. */
const confirmLeaving = (event) => event.preventDefault();

const fileInput = (body) => body.querySelector('input[type="file"]');

export default class extends Controller {
    static targets = ['heading', 'progress', 'failures', 'body'];

    /** Stimulus calls this for the first body and for the one swapped in after a batch. */
    bodyTargetConnected(body) {
        const input = fileInput(body);
        if (input) {
            input.multiple = true;
        }
    }

    disconnect() {
        removeEventListener('beforeunload', confirmLeaving);
    }

    async upload(event) {
        if (this.bodyTarget.inert) {
            event.preventDefault(); // A second press before the browser applied `inert`.

            return;
        }

        // Remove, Make cover, or nothing chosen: the browser's.
        const files = [...(fileInput(event.target)?.files ?? [])];
        if (0 === files.length) {
            return;
        }

        event.preventDefault();
        this.failuresTarget.replaceChildren();
        this.bodyTarget.inert = true;
        addEventListener('beforeunload', confirmLeaving);

        let body = this.bodyTarget; // The latest answer's; the page gets it at the end.
        let added = 0;
        let stopped = false;
        try {
            for (const [index, file] of files.entries()) {
                const input = fileInput(body);
                if (stopped) {
                    this.fail(file, 'not sent');
                } else if (!input) {
                    this.fail(file, 'not sent: there is no room for it');
                } else if (file.size > MAX_BYTES) {
                    this.fail(file, 'not sent: it is larger than 10 MB');
                } else {
                    this.progressTarget.textContent = `Adding ${index + 1} of ${files.length}: ${file.name}`;
                    const page = await this.send(input, file);
                    body = page?.querySelector('[data-photo-upload-target="body"]') ?? body;

                    const flash = this.flashOf(page);
                    if (!flash) {
                        this.fail(file, 'not confirmed. Reload the page to see whether it was added');
                        stopped = true;
                    } else if (flash.matches('.flash-error')) {
                        this.fail(file, flash.textContent.trim());
                    } else {
                        added += 1;
                    }
                }
            }
        } finally {
            this.finish(body);
            this.progressTarget.textContent = `${added} of ${files.length} ${1 === files.length ? 'photo' : 'photos'} added.`;
        }
    }

    /** The page the upload ended on, or null when no whole answer came back. */
    async send(input, file) {
        const data = new FormData(input.form);
        data.set(input.name, file); // The field holds every chosen file: exactly this one goes.

        try {
            const response = await fetch(input.form.action, { method: 'POST', body: data, headers: { Accept: 'text/html' } });

            return new DOMParser().parseFromString(await response.text(), 'text/html');
        } catch {
            return null;
        }
    }

    /** The flash about this file. A page without the Photos section (login, 404, 413, 500) has no answer. */
    flashOf(page) {
        return page?.querySelector('[data-photo-upload-target="body"]')
            ? page.querySelector('.flash-error') ?? page.querySelector('.flash-success')
            : null;
    }

    fail(file, reason) {
        const line = document.createElement('li');
        line.textContent = `${file.name} — ${reason}`;
        this.failuresTarget.append(line);
    }

    /** Always runs. Focus goes to the heading unless the person has moved it out of the section's body. */
    finish(body) {
        const old = this.bodyTarget;
        const focusLost = document.activeElement === document.body || old.contains(document.activeElement);

        removeEventListener('beforeunload', confirmLeaving);
        old.inert = false;
        if (body !== old) {
            old.replaceWith(body);
        } else if (fileInput(old)) {
            fileInput(old).value = ''; // Or the next press would send the same files again.
        }

        if (focusLost) {
            this.headingTarget.focus();
        }
    }
}
