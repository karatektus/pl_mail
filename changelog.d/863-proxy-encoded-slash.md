**Images whose address carries an encoded slash load again.** Image CDNs that put the original
image's address inside their own (`…/fetch/https%3A%2F%2F…`) came out as blank space, even after
"Show images": the proxy received the address with `/` in place of `%2F` and refused it as wrongly
signed.
