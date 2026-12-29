{{--
    window.billingReadPdf(file): estrae le parole di un PDF con la loro posizione, nel formato che legge
    App\Domain\Treasury\Pdf\PdfDocument. pdf.js è servito da qui e non da un CDN: i PDF sono della banca.
--}}
<script>
    window.billingReadPdf = async (file) => {
        let pdfjs, document;

        try {
            pdfjs = await import(@js(asset('vendor/pdfjs/pdf.min.js').'?v=6.5.438'));
            pdfjs.GlobalWorkerOptions.workerSrc = @js(asset('vendor/pdfjs/pdf.worker.min.js').'?v=6.5.438');
        } catch (error) {
            console.error(error);
            throw new Error('Il lettore dei PDF non si è caricato: ricarica la pagina e riprova.');
        }

        try {
            document = await pdfjs.getDocument({ data: new Uint8Array(await file.arrayBuffer()) }).promise;
        } catch (error) {
            throw new Error(error?.name === 'PasswordException'
                ? 'Il PDF è protetto da password: salvane una copia senza password e riprova.'
                : 'Il file è danneggiato o non è un PDF.');
        }

        const round = (value) => Math.round(value * 100) / 100;
        const words = [];

        try {
            for (let number = 1; number <= document.numPages; number++) {
                const page = await document.getPage(number);
                const viewport = page.getViewport({ scale: 1 });
                const content = await page.getTextContent();

                for (const item of content.items) {
                    if (!item.str?.trim()) {
                        continue;
                    }

                    // La finestra tiene conto delle pagine ruotate; le scritte in verticale a margine non servono
                    const matrix = pdfjs.Util.transform(viewport.transform, item.transform);

                    if (Math.abs(matrix[1]) > Math.abs(matrix[0])) {
                        continue;
                    }

                    const height = Math.hypot(matrix[2], matrix[3]) || item.height || 9;
                    const charWidth = item.width / item.str.length;

                    for (const match of item.str.matchAll(/\S+/g)) {
                        const left = matrix[4] + match.index * charWidth;
                        words.push([number, round(left), round(left + match[0].length * charWidth), round(-matrix[5]), round(height), match[0]]);
                    }
                }

                page.cleanup();
            }
        } finally {
            document.loadingTask?.destroy();
        }

        return JSON.stringify({ format: @js(\App\Domain\Treasury\Pdf\PdfDocument::FORMAT), words });
    };
</script>
