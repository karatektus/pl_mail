**Pictures a newsletter offers in several sizes show once images are shown.** A mail can give
the browser a choice of images with `<picture>` and `srcset`, and the browser draws the one that
fits instead of the plain image. Only the plain image went through the image proxy, so the chosen
one was refused and drawn as a broken image, even after **Show images**, often a newsletter's
whole header. Every image in the choice now goes through the proxy, and stays blocked
until images are shown, like any other remote image.
