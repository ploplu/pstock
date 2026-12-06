// Render every <div data-qr="..."> as an SVG QR code (uses assets/vendor/qrcode.min.js).
document.querySelectorAll('[data-qr]').forEach(function (el) {
    var qr = qrcode(0, 'M');
    qr.addData(el.dataset.qr);
    qr.make();
    el.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 0, scalable: true });
});
