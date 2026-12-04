**The phone app's "Attach from" can show previews and a photo grid, as the web's picker does.**
`GET /jmap/integrations/{id}/thumbnail` hands an app a file's preview with its usual credential
(named by `thumbnailUrl` in `urn:plmail:params:jmap:integrations`), `Integration/get` says which
connections have previews (`canThumbnail`) and which are photo libraries (`isMediaLibrary`), and
`Integration/browse` carries the date bar's months (`buckets`). No schema change.
[#943](https://github.com/karatektus/pl_mail/issues/943).
