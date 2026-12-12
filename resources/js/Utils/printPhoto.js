const BRIDGE_URL = "http://127.0.0.1:9200";

function toAbsoluteUrl(url) {
    try {
        return new URL(url, window.location.origin).href;
    } catch {
        return url;
    }
}

function loadImage(src, useCors = false) {
    return new Promise((resolve, reject) => {
        const img = new Image();
        if (useCors) {
            img.crossOrigin = "anonymous";
        }
        img.onload = () => resolve(img);
        img.onerror = () =>
            reject(new Error("Gagal mengunduh gambar untuk dicetak."));
        img.src = src;
    });
}

// Helper gambar dengan perilaku seperti CSS object-fit: cover
function drawImageCover(ctx, img, x, y, w, h) {
    const imgRatio = img.naturalWidth / (img.naturalHeight || 1);
    const boxRatio = w / h;

    let sx = 0;
    let sy = 0;
    let sw = img.naturalWidth;
    let sh = img.naturalHeight;

    if (imgRatio > boxRatio) {
        sw = img.naturalHeight * boxRatio;
        sx = (img.naturalWidth - sw) / 2;
    } else {
        sh = img.naturalWidth / boxRatio;
        sy = (img.naturalHeight - sh) / 2;
    }

    ctx.drawImage(img, sx, sy, sw, sh, x, y, w, h);
}

// Gabungkan 2 strip 2R identik kiri & kanan menjadi 1 lembar 4R (100x148mm @ ~300 DPI)
function build2RDoubleDataUrl(img) {
    const canvasWidth = 1200;
    const canvasHeight = 1776;
    const halfWidth = canvasWidth / 2;

    const canvas = document.createElement("canvas");
    canvas.width = canvasWidth;
    canvas.height = canvasHeight;

    const ctx = canvas.getContext("2d");
    ctx.fillStyle = "#ffffff";
    ctx.fillRect(0, 0, canvasWidth, canvasHeight);

    drawImageCover(ctx, img, 0, 0, halfWidth, canvasHeight);
    drawImageCover(ctx, img, halfWidth, 0, halfWidth, canvasHeight);

    return canvas.toDataURL("image/jpeg", 0.95);
}

async function isBridgeHealthy() {
    try {
        const res = await fetch(`${BRIDGE_URL}/health`, {
            method: "GET",
            signal: AbortSignal.timeout(1500),
        });
        if (!res.ok) return false;
        const data = await res.json().catch(() => ({}));
        return Boolean(data?.ok);
    } catch {
        return false;
    }
}

async function printViaBridge(imageUrl, copies) {
    const absoluteUrl = toAbsoluteUrl(imageUrl);
    const payload = { copies };

    // Cek rasio gambar untuk mendeteksi strip 2R
    const img = await loadImage(absoluteUrl, true);
    const aspectRatio = img.naturalWidth / (img.naturalHeight || 1);
    const is2RStrip = aspectRatio <= 0.45;

    if (is2RStrip) {
        payload.dataUrl = build2RDoubleDataUrl(img);
    } else {
        payload.imageUrl = absoluteUrl;
    }

    const res = await fetch(`${BRIDGE_URL}/print`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload),
        signal: AbortSignal.timeout(15000),
    });

    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data?.ok) {
        throw new Error(data?.error || `Bridge Print HTTP ${res.status}`);
    }

    return data;
}

function printViaIframe(imageUrl, copies) {
    return new Promise((resolve, reject) => {
        const existing = document.getElementById("selfbooth-print-frame");
        if (existing) existing.remove();

        loadImage(imageUrl, false)
            .then((preload) => {
                const iframe = document.createElement("iframe");
                iframe.id = "selfbooth-print-frame";
                iframe.style.position = "fixed";
                iframe.style.right = "0";
                iframe.style.bottom = "0";
                iframe.style.width = "100mm";
                iframe.style.height = "148mm";
                iframe.style.opacity = "0";
                iframe.style.border = "0";
                iframe.style.pointerEvents = "none";
                iframe.style.zIndex = "-9999";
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

                const pagesHtml = Array.from({ length: copies })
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
            margin: 0;
            padding: 0;
            background: #ffffff;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .page {
            width: 100mm;
            height: 147.8mm;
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
            height: 147.8mm;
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
                            setTimeout(() => iframe.remove(), 3000);
                            resolve();
                        };

                        win.onafterprint = cleanup;
                        win.focus();
                        win.print();

                        // Fallback jika onafterprint tidak terpanggil di mode kiosk
                        setTimeout(cleanup, 10000);
                    } catch (err) {
                        iframe.remove();
                        reject(err);
                    }
                };

                const iframeImgs = Array.from(doc.querySelectorAll("img"));
                Promise.all(
                    iframeImgs.map((img) => {
                        if (img.complete && img.naturalWidth > 0) {
                            return img.decode
                                ? img.decode().catch(() => { })
                                : Promise.resolve();
                        }
                        return new Promise((res) => {
                            img.onload = () => {
                                if (img.decode) {
                                    img.decode().catch(() => { }).finally(res);
                                } else {
                                    res();
                                }
                            };
                            img.onerror = res;
                        });
                    }),
                ).then(() => {
                    setTimeout(executePrint, 300);
                });
            })
            .catch(reject);
    });
}

export async function printCompositePhoto(imageUrl, copies = 1) {
    if (!imageUrl) {
        throw new Error("URL foto kosong.");
    }

    const safeCopies = Math.max(1, Math.min(10, Number(copies) || 1));

    // Prioritas 1: Silent print via Local Bridge macOS (Canon SELPHY CP1500)
    const bridgeReady = await isBridgeHealthy();
    if (bridgeReady) {
        try {
            return await printViaBridge(imageUrl, safeCopies);
        } catch (err) {
            console.warn(
                "Local Print Bridge gagal, fallback ke iframe window.print():",
                err,
            );
        }
    }

    // Prioritas 2: Fallback cetak lewat iframe browser
    return printViaIframe(imageUrl, safeCopies);
}