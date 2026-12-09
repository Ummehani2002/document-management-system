/**
 * Read Reference + Subject (Title / Description / Description of Works) from PDF pages 1–2.
 * Prefers vision AI when configured; falls back to image OCR for every document.
 */
(function (global) {
    'use strict';

    function ensureLibs() {
        if (typeof pdfjsLib === 'undefined') {
            throw new Error('pdf.js is not loaded');
        }
        if (!pdfjsLib.GlobalWorkerOptions.workerSrc) {
            pdfjsLib.GlobalWorkerOptions.workerSrc =
                'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';
        }
    }

    function withTimeout(promise, ms, label) {
        return new Promise(function (resolve, reject) {
            var timer = setTimeout(function () {
                reject(new Error((label || 'OCR') + ' timed out after ' + ms + 'ms'));
            }, ms);
            promise.then(
                function (value) {
                    clearTimeout(timer);
                    resolve(value);
                },
                function (err) {
                    clearTimeout(timer);
                    reject(err);
                }
            );
        });
    }

    async function loadPdf(source) {
        ensureLibs();
        if (typeof source === 'string') {
            return pdfjsLib.getDocument({ url: source, withCredentials: true }).promise;
        }
        var buf = await source.arrayBuffer();
        return pdfjsLib.getDocument({ data: buf }).promise;
    }

    async function renderPageToCanvas(page, scale) {
        var viewport = page.getViewport({ scale: scale || 2.8 });
        var canvas = document.createElement('canvas');
        canvas.width = viewport.width;
        canvas.height = viewport.height;
        var ctx = canvas.getContext('2d', { willReadFrequently: true });
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        await page.render({
            canvasContext: ctx,
            viewport: viewport
        }).promise;
        return canvas;
    }

    function enhanceForOcr(sourceCanvas) {
        var canvas = document.createElement('canvas');
        canvas.width = sourceCanvas.width;
        canvas.height = sourceCanvas.height;
        var ctx = canvas.getContext('2d', { willReadFrequently: true });
        ctx.drawImage(sourceCanvas, 0, 0);
        var img = ctx.getImageData(0, 0, canvas.width, canvas.height);
        var d = img.data;
        for (var i = 0; i < d.length; i += 4) {
            var g = 0.299 * d[i] + 0.587 * d[i + 1] + 0.114 * d[i + 2];
            g = (g - 128) * 1.55 + 128;
            if (g < 0) g = 0;
            if (g > 255) g = 255;
            d[i] = d[i + 1] = d[i + 2] = g;
        }
        ctx.putImageData(img, 0, 0);
        return canvas;
    }

    function cropBand(sourceCanvas, y0Ratio, y1Ratio) {
        var y0 = Math.floor(sourceCanvas.height * y0Ratio);
        var y1 = Math.floor(sourceCanvas.height * y1Ratio);
        var h = Math.max(60, y1 - y0);
        var canvas = document.createElement('canvas');
        canvas.width = sourceCanvas.width;
        canvas.height = h;
        canvas.getContext('2d').drawImage(
            sourceCanvas,
            0, y0, sourceCanvas.width, h,
            0, 0, sourceCanvas.width, h
        );
        return canvas;
    }

    function looksLikeContractTitleOnly(text) {
        var value = String(text || '');
        if (/Material\s*[:\-]\s*[A-Za-z]/i.test(value)
            || /Material\s+Submittal\s+for\b/i.test(value)
            || /Material\s+Description\s*[:\-]?\s*[A-Za-z0-9]/i.test(value)
            || /Material\s+Title\s*[:\-]?\s*[A-Za-z0-9]/i.test(value)) {
            return false;
        }
        return /SUPPLY\s*(?:&|AND)\s*INSTALLATION/i.test(value)
            && /(?:JOURI\s+HILLS|EDEN\s+HILLS|DUBAI\s+HILLS|WASL\s+GATE|PUBLIC\s+REALM)/i.test(value);
    }

    function hasFilledSubjectPhrase(text) {
        if (looksLikeContractTitleOnly(text)) {
            return false;
        }
        return /Inspection\s+request\s+for\b/i.test(text)
            || /Material\s+Submittal\s+for\b/i.test(text)
            || /Material\s+Inspection\s+(?:request|for)\s+[A-Za-z0-9(]/i.test(text)
            || /(?:^|\n)\s*Material\s*[:\-]\s*[A-Za-z][^\n]{2,80}/im.test(text)
            || /Steel\s+Reinforcement/i.test(text)
            || /Palm\s+tree\s+pits/i.test(text)
            || /as\s+shown\s+in\s+the\s+attached\s+drawing/i.test(text)
            || /Title\s*[\/&]\s*(?:Subject|Description)\s*[:\-]?\s*[A-Za-z0-9].{12,}/i.test(text)
            || /Material\s+Description\s*[:\-]?\s*[A-Za-z0-9].{8,}/i.test(text)
            || /Drawing\s*Title\s*[:\-]?\s*[A-Za-z0-9].{8,}/i.test(text)
            || /Method\s*Statement\s*Title\s*[:\-]?\s*[A-Za-z0-9].{8,}/i.test(text)
            || /Subject\s*[:\-]\s*[A-Za-z0-9].{12,}/i.test(text);
    }

    async function ocrCanvas(canvas, onProgress, label) {
        if (typeof Tesseract === 'undefined') {
            throw new Error('tesseract.js is not loaded');
        }
        onProgress(label || 'OCR…');
        var enhanced = enhanceForOcr(canvas);
        var result = await Tesseract.recognize(enhanced, 'eng');
        return String((result && result.data && result.data.text) || '').trim();
    }

    function mergeUniqueTexts(parts) {
        var out = [];
        var seen = {};
        parts.forEach(function (part) {
            var t = String(part || '').trim();
            if (!t) return;
            var key = t.slice(0, 180).toLowerCase();
            if (seen[key]) return;
            seen[key] = true;
            out.push(t);
        });
        return out.join('\n\n').trim();
    }

    async function renderFirstPageJpeg(source, scale) {
        var pdf = await loadPdf(source);
        var page = await pdf.getPage(1);
        var canvas = await renderPageToCanvas(page, scale || 2.0);
        return {
            dataUrl: canvas.toDataURL('image/jpeg', 0.82),
            mime: 'image/jpeg'
        };
    }

    async function extractEmbeddedPageText(source, maxPages) {
        var pdf = await loadPdf(source);
        var pages = Math.min(maxPages || 1, pdf.numPages || 1);
        var chunks = [];
        for (var p = 1; p <= pages; p++) {
            var page = await pdf.getPage(p);
            var textContent = await page.getTextContent();
            var items = textContent.items || [];
            var lines = [];
            var currentY = null;
            var buffer = [];
            items.forEach(function (item) {
                var y = item.transform ? Math.round(item.transform[5]) : 0;
                if (currentY !== null && Math.abs(y - currentY) > 2) {
                    var line = buffer.join(' ').replace(/\s+/g, ' ').trim();
                    if (line) lines.push(line);
                    buffer = [];
                }
                currentY = y;
                buffer.push(item.str || '');
            });
            var last = buffer.join(' ').replace(/\s+/g, ' ').trim();
            if (last) lines.push(last);
            var text = lines.join('\n').trim();
            if (text) chunks.push(text);
        }
        return chunks.join('\n\n').trim();
    }

    function pageTextHasMailHeader(text) {
        return /REFERENCE\s+NUMBER|MAIL\s+TYPE|EMPLOYER'?S?\s+INSTRUCTION/i.test(String(text || ''));
    }

    function embeddedLooksLikePage(text) {
        var value = String(text || '').replace(/\s+/g, ' ').trim();
        if (value.length < 80) {
            return false;
        }
        var words = value.match(/[A-Za-z]{3,}/g) || [];
        return words.length >= 8;
    }

    async function extractViaAi(source, options, onProgress) {
        if (!options.aiExtractUrl) {
            return null;
        }
        onProgress('AI reading Description / Title…');
        var image = await renderFirstPageJpeg(source, 2.0);
        var pageText = String(options.pageTextHint || '').trim();
        var res = await fetch(options.aiExtractUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': options.csrf || '',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify({
                image: image.dataUrl,
                mime: image.mime,
                document_id: options.documentId || null,
                page_text: pageText ? pageText.slice(0, 12000) : null
            })
        });
        if (res.status === 503) {
            return null;
        }
        if (!res.ok) {
            return null;
        }
        var data = await res.json();
        if (!data || !data.ok || !data.ocr_text) {
            return null;
        }
        return data;
    }

    async function extractWithTesseract(source, options, onProgress) {
        if (typeof Tesseract === 'undefined') {
            return '';
        }
        var maxPages = options.maxPages || 2;
        var pdf = await loadPdf(source);
        var pages = Math.min(maxPages, pdf.numPages || 1);
        var chunks = [];

        for (var p = 1; p <= pages; p++) {
            onProgress('Reading page ' + p + ' of ' + pages + '…');
            var page = await pdf.getPage(p);
            var textContent = await page.getTextContent();
            var layer = (textContent.items || [])
                .map(function (item) { return item.str || ''; })
                .join(' ')
                .replace(/\s+/g, ' ')
                .trim();

            var fullCanvas = await renderPageToCanvas(page, p === 1 ? 2.8 : 2.2);
            var fullOcr = await ocrCanvas(fullCanvas, onProgress, 'OCR page ' + p + '…');

            var bandOcr = '';
            var titleBandOcr = '';
            var detailOcr = '';
            if (p === 1) {
                onProgress('Reading Description / Title…');
                bandOcr = await ocrCanvas(cropBand(fullCanvas, 0.18, 0.55), onProgress, 'Reading Description / Title…');
                titleBandOcr = await ocrCanvas(cropBand(fullCanvas, 0.08, 0.32), onProgress, 'Reading Reference / header…');
                if (!hasFilledSubjectPhrase(mergeUniqueTexts([layer, fullOcr, bandOcr, titleBandOcr]))) {
                    onProgress('Reading description detail…');
                    var sharp = await renderPageToCanvas(page, 3.4);
                    detailOcr = await ocrCanvas(cropBand(sharp, 0.22, 0.50), onProgress, 'Reading description detail…');
                }
            }

            var pageText = mergeUniqueTexts([layer, fullOcr, titleBandOcr, bandOcr, detailOcr]);
            if (pageText) {
                chunks.push(pageText);
            }
        }

        return chunks.join('\n\n').trim();
    }

    /**
     * @param {File|Blob|string} source
     * @param {{maxPages?: number, timeoutMs?: number, onProgress?: function, aiExtractUrl?: string, csrf?: string, documentId?: number|string}} options
     */
    async function extractPdfFormText(source, options) {
        options = options || {};
        var timeoutMs = options.timeoutMs || 90000;
        var onProgress = typeof options.onProgress === 'function' ? options.onProgress : function () {};

        var work = (async function () {
            // Typed text layer wins only when it already has a real Subject / Material name.
            // Contract Title alone (JOURI HILLS SUPPLY & INSTALLATION…) is not enough —
            // keep going to vision / OCR so Material: can fill Document Subject.
            var embedded = '';
            try {
                embedded = await extractEmbeddedPageText(source, 2);
            } catch (err) {
                embedded = '';
            }
            var embeddedUsable = embedded
                && !looksLikeContractTitleOnly(embedded)
                && (pageTextHasMailHeader(embedded) || hasFilledSubjectPhrase(embedded));
            if (embeddedUsable) {
                return embedded;
            }

            try {
                var aiOptions = Object.assign({}, options, { pageTextHint: embedded || '' });
                var ai = await extractViaAi(source, aiOptions, onProgress);
                if (ai && ai.subject && ai.subject !== '—' && ai.ocr_text
                    && !looksLikeContractTitleOnly(ai.subject)
                    && !looksLikeContractTitleOnly(ai.ocr_text)) {
                    return ai.ocr_text;
                }
                if (ai && ai.ocr_text && hasFilledSubjectPhrase(ai.ocr_text)) {
                    return ai.ocr_text;
                }
            } catch (err) {
                console.warn('AI form extract skipped', err);
            }

            var tess = await extractWithTesseract(source, options, onProgress);
            if (tess && tess.length >= 20) {
                return tess;
            }
            // Last resort: typed layer even if weak (better than empty for Ref. No.).
            return embedded || tess || '';
        })();

        return withTimeout(work, timeoutMs, 'PDF form OCR');
    }

    global.DmsPdfOcr = {
        extractPdfFormText: extractPdfFormText,
        withTimeout: withTimeout,
        hasFilledSubjectPhrase: hasFilledSubjectPhrase,
        renderFirstPageJpeg: renderFirstPageJpeg
    };
})(window);
