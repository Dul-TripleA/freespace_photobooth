export function printCompositePhoto(imageUrl, copies = 1) {
    return new Promise((resolve, reject) => {
        if (!imageUrl) {
            reject(new Error("URL foto kosong."));
            return;
        }

        // Bersihkan iframe print sebelumnya jika masih tersisa
        const existing = document.getElementById("selfbooth-print-frame");
        if (existing) existing.remove();

        // Preload gambar dulu agar tidak mencetak halaman putih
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

            const count = Math.max(1, Number(copies) || 1);
            const pagesHtml = Array.from({ length: count })
                .map(
                    () => `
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
    <title>Print 4R</title>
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
        .page img {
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

                    // Fallback agar promise tetap selesai di mode --kiosk-printing
                    setTimeout(cleanup, 10000);
                } catch (err) {
                    iframe.remove();
                    reject(err);
                }
            };

            const iframeImg = doc.querySelector("img");
            if (iframeImg && !iframeImg.complete) {
                iframeImg.onload = () => setTimeout(executePrint, 300);
                iframeImg.onerror = () => {
                    iframe.remove();
                    reject(new Error("Gagal memuat gambar ke frame cetak."));
                };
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