// One worker serves all thumbnails and open documents on this administration page.
import {getDocument, GlobalWorkerOptions, PDFWorker} from './pdfjs/pdf.js';

GlobalWorkerOptions.workerSrc = new URL('./pdfjs/pdf.worker.js', import.meta.url).href;
let worker, leaving = false;
window.addEventListener('pagehide', event => {
    if (event.persisted) return;
    leaving = true;
    worker?.destroy();
});
export function openDocument(source) {
    if (leaving) throw new Error('Page fermée.');
    worker ??= new PDFWorker();
    return getDocument({...source,worker,useSystemFonts:true,isEvalSupported:false});
}
