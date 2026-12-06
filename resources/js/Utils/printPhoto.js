export function printCompositePhoto(imageUrl, copies = 1) {
    return new Promise((resolve, reject) => {
        if (!imageUrl) {
            reject(new Error("URL foto kosong."));
            return;
        }

        const existing = document.getElementById("selfbooth-print-frame");
        if (existing) existing.remove();

        const preload = new Image();
        preload.onload = () => {
            const iframe = document.createElement("iframe");
            iframe.id = "selfbooth-print-frame";
            iframe.style.position = "fixed";
            iframe.style.left = "-9999px";
            iframe.style.top = "0";
            iframe.style.width = "100mm";
            iframe.style.height = "148mm";
            iframe.style.border = "0";
            iframe.style.visibility = "hidden";
            document.body.appendChild(iframe);

            const doc = iframe.contentWindow?.document;
            if (!doc) {
                iframe.remove();
                reject(new Error("Gagal membuat frame cetak."));
                return;
            }

            // Deteksi otomatis strip 2R (misal 600x1800 -> rasio 0.333 <= 0.45)
            const aspectRatio =
                preload.naturalWidth / (preload.naturalHeight || 1);
            const is2RStrip = aspectRatio <= 0.45;

            const count = Math.max(1, Number(copies) || 1);
            const pagesHtml = Array.from({ length: count })
                .map(() =>
                    is2RStrip
                        ? `
                        <div class="page page-2r">
                            <div class="strip">
                                <img src="${imageUrl}" alt="2R Strip Left" />
                            </div>
                            <div class="strip">
                                <img src="${imageUrl}" alt="2R Strip Right" />
                            </div>
                        </div>
                    `
                        : `
                        <div class="page">
                            <img src="${imageUrl}" alt="Composite Photo" />
                        </div>
                    `,
                )
                .join("");

            doc.open();
            doc.write(`<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8" />
    <title>Print ${is2RStrip ? "2R x2 on 4R" : "4R"}</title>
    <style>
        @page {
            size: 100mm 148mm;
            margin: 0;
        }
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }
        html, body {
            width: 100mm;
            height: 148mm;
            margin: 0;
            padding: 0;
            background: #ffffff;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .page {
            width: 100mm;
            height: 148mm;
            overflow: hidden;
            page-break-after: always;
            break-after: page;
        }
        .page:last-child {
            page-break-after: auto;
            break-after: auto;
        }
        .page > img {
            display: block;
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        /* Layout 2R: 2 strip identik kiri & kanan memenuhi kertas 4R (100x148mm) */
        .page-2r {
            display: flex;
            flex-direction: row;
            align-items: stretch;
            justify-content: stretch;
        }
        .page-2r .strip {
            width: 50mm;
            height: 148mm;
            overflow: hidden;
            flex: 0 0 50mm;
        }
        .page-2r .strip img {
            display: block;
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
    </style>
</head>
<body>${pagesHtml}</body>
</html>`);
            doc.close();

            const executePrint = () => {
                try {
                    const win = iframe.contentWindow;
                    if (!win) {
                        iframe.remove();
                        reject(new Error("Window cetak tidak tersedia."));
                        return;
                    }

                    let done = false;
                    const cleanup = () => {
                        if (done) return;
                        done = true;
                        setTimeout(() => iframe.remove(), 2000);
                        resolve();
                    };

                    win.onafterprint = cleanup;
                    win.focus();
                    win.print();

                    setTimeout(cleanup, 10000);
                } catch (err) {
                    iframe.remove();
                    reject(err);
                }
            };

            const iframeImgs = Array.from(doc.querySelectorAll("img"));
            const pending = iframeImgs.filter((img) => !img.complete);

            if (pending.length > 0) {
                let loaded = 0;
                pending.forEach((img) => {
                    const onDone = () => {
                        loaded++;
                        if (loaded >= pending.length) {
                            setTimeout(executePrint, 300);
                        }
                    };
                    img.onload = onDone;
                    img.onerror = onDone;
                });
            } else {
                setTimeout(executePrint, 300);
            }
        };

        preload.onerror = () => {
            reject(new Error("Gagal mengunduh gambar untuk dicetak."));
        };
        preload.src = imageUrl;
    });
}