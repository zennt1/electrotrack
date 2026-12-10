# Third-party libraries bundled in assets/

| Library | Version | License | Used for |
|---|---|---|---|
| Bootstrap | 5.3.3 | MIT | Page layout and components |
| Bootstrap Icons | 1.11.3 | MIT | Icons |
| Chart.js | 4.4.3 | MIT | Dashboard and report charts |
| html5-qrcode | 2.3.8 | Apache-2.0 | Live camera scanning (ZXing based) |
| ZBar (via @undecaf/zbar-wasm) | 0.11.0 | LGPL-2.1-or-later | Barcode decoding for photos and live frames |
| JsBarcode | 3.11.6 | MIT | Drawing barcodes on the demo sheet |
| qrcode-generator | 1.4.4 | MIT | Pairing QR code |

The libraries are included unmodified. ZBar is LGPL: you may replace `assets/js/vendor/zbar-wasm.js` with another build of the same library.
