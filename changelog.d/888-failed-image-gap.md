**An image that cannot be loaded no longer leaves a large blank square in the mail.** When an
image's server was down, refused the request or was blocked by a DNS filter, the image was replaced
by a 1×1 pixel, and a banner set to fill the width stretched that pixel into a square as tall as the
mail is wide. Such an image now takes no height, also when the mail gives its width and height as
attributes. A height the mail sets in CSS is still kept. No schema change.
[#888](https://github.com/karatektus/pl_mail/issues/888), by @robertobasile84.
