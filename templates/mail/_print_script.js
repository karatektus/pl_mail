// The print page's one script, after keepDeclaredPictureSize() from
// _declared_picture_size.js. See MessagePrintScript.
//
// `load` waits for every picture, arrived or failed. One that arrived knows
// its own size; one the proxy could not fetch came back as its 0x0 SVG, and a
// blocked one is still its placeholder. Only the first is given its declared
// size (#1374), then the dialog opens on the page as it will print.
window.addEventListener("load", function () {
    "use strict";
    document.querySelectorAll(".body img[height]").forEach(function (img) {
        if (img.naturalWidth && img.naturalHeight && !img.hasAttribute("data-plmail-blocked")) {
            keepDeclaredPictureSize(img);
        }
    });
    window.print();
});
