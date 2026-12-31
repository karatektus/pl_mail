// A picture in the size its sender declared (#1362), for the reading frame and
// the print page alike (#1374): one rule in one place, put in front of each
// page's own script by MessageFrameScript and MessagePrintScript.
//
// Both pages style a mail's pictures `max-width: 100%; height: auto`, which
// lets a wide one shrink in proportion, but takes the proportion from the
// file: a 1x1 spacer declared 600x20 became a square of 600. The caller passes
// only a picture that arrived, because `height: auto` is also what makes one
// that failed take no room.
function keepDeclaredPictureSize(img) {
    "use strict";
    var pixels = function (value) {
        var m = /^\s*(\d+(?:\.\d+)?)(?:px)?\s*$/i.exec(value || "");
        return m ? +m[1] : 0;
    };
    var height = pixels(img.getAttribute("height"));
    if (!height || img.style.height !== "") { return; }

    var width = pixels(img.style.width) || pixels(img.getAttribute("width"));
    if (width) {
        img.style.aspectRatio = width + " / " + height;
    } else if (!img.hasAttribute("width") && img.style.width === "") {
        img.style.width = height * img.naturalWidth / img.naturalHeight + "px";
    } else if (img.naturalHeight < height) {
        // As wide as its column: no proportion to keep. Smaller than the
        // height it is given, so a spacer and not a photograph.
        img.style.height = height + "px";
    }
}
