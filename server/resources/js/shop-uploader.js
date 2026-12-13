// Customer file picker: counts pages in the browser (pdf.js, loaded only when needed),
// registers the file with the Livewire component, then uploads it to uploads.{index}.
const MAX_BYTES = 100 * 1024 * 1024;

async function countPages(file) {
    if (file.type === 'image/jpeg' || file.type === 'image/png') {
        return 1;
    }

    const pdfjs = await import('pdfjs-dist');
    const worker = await import('pdfjs-dist/build/pdf.worker.min.mjs?url');
    pdfjs.GlobalWorkerOptions.workerSrc = worker.default;

    // pdf.js 6: the loading task, not the document, owns cleanup.
    const task = pdfjs.getDocument({ data: await file.arrayBuffer() });
    const pages = (await task.promise).numPages;
    await task.destroy();

    return pages;
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('shopUploader', () => ({
        progress: {},
        error: null,

        get uploading() {
            return Object.keys(this.progress).length > 0;
        },

        async pick(event) {
            this.error = null;

            for (const file of [...event.target.files]) {
                await this.add(file);
            }

            event.target.value = '';
        },

        async add(file) {
            if (file.size > MAX_BYTES) {
                this.error = `${file.name} is larger than 100 MB.`;
                return;
            }

            let pages;
            try {
                pages = await countPages(file);
            } catch {
                this.error = `${file.name} could not be opened. It may be password-protected or damaged.`;
                return;
            }

            const index = await this.$wire.addItem(file.name, pages);
            this.progress[index] = 0;

            this.$wire.upload(
                `uploads.${index}`,
                file,
                () => delete this.progress[index],
                () => {
                    delete this.progress[index];
                    this.error = `Uploading ${file.name} failed. Please try again.`;
                    this.$wire.removeItem(index);
                },
                (e) => (this.progress[index] = e.detail.progress),
            );
        },
    }));
});
