# API

# upload

- URL https://pictshare.net/api/upload
- Method: POST file
- Post var name: file
- Answer type: JSON

If the upload was successful answer will look like this

```json
{
    "status":"ok",
    "hash":"y1b6hr.jpg",
    "url":"https://pictshare.net/y1b6hr.jpg"
}
```

If there is an error the server will answer with status:err and a reason

```json
{
    "status":"err",
    "reason":"Unsupported filetype"
}
```

### Examples

1. Uploading a file called test.jpg via curl

```curl -F "file=@test.jpg" https://pictshare.net/api/upload```

Answer from the server:
```json
{"status":"ok","hash":"y1b6hr.jpg","url":"https://pictshare.net/y1b6hr.jpg"}
```

2. Uploading from the commandline using alias, requires `jq` package for json response decoding

Put this in your `.bashrc` or `.zshrc`:
```
pict () {
    curl -s -F "file=@${1:--}" https://pictshare.net/api/upload | jq -r '.url';
}
```

Usage:
```
$ cat path/to/image.jpg | pict
```

Repsonse:
```
https://pictshare.net/y1b6hr.jpg
```

# geturl.php

- URL https://pictshare.net/api/geturl.php
- Method: GET
- Var name: url
- Answer type: JSON

Upload content by providing a link to the content. If the link points to a website, the HTML of the page is uploaded as a text bin.

```json
{
    "status":"ok",
    "hash":"y1b6hr.jpg",
    "url":"https://pictshare.net/y1b6hr.jpg",
    "delete_code": "aqxqlv3kqokxd15xpkqp8zjljpqerveu",
    "delete_url":   "https://pictshare.net/delete_aqxqlv3kqokxd15xpkqp8zjljpqerveu/2mr2va.txt"
}
```

If there is an error the server will answer with status:err and a reason

```json
{
    "status":"err",
    "reason":"Unsupported filetype"
}
```

### Examples

1. Uploading the HTML of xkcd.com

```curl -s https://pictshare.net/api/geturl.php?url=https://xkcd.com```

Answer from the server:
```json
{
  "status": "ok",
  "hash": "2mr2va.txt",
  "url": "https://pictshare.net/2mr2va.txt",
  "filetype": "text",
  "delete_code": "aqxqlv3kqokxd15xpkqp8zjljpqerveu",
  "delete_url": "https://pictshare.net/delete_aqxqlv3kqokxd15xpkqp8zjljpqerveu/2mr2va.txt"
}
```

2. Uploading a Video from Imgur

```curl https://pictshare.net/api/geturl.php?url=https://i.imgur.com/qQstLQt.mp4```

Answer from the server:

```json
{
  "status": "ok",
  "hash": "u0ni1m.mp4",
  "url": "https://pictshare.net/u0ni1m.mp4",
  "filetype": "mp4",
  "delete_code": "aqxqlv3kqokxd15xpkqp8zjljpqerveu",
  "delete_url": "https://pictshare.net/delete_aqxqlv3kqokxd15xpkqp8zjljpqerveu/u0ni1m.mp4"
}
```

3. Uploading from the commandline using alias, requires `jq` package for json response decoding

Put this in your `.bashrc` or `.zshrc`:
```
pictget () {
    curl -s "hhttps://pictshare.net/api/geturl.php?url=$1" | jq -r '.url';
}
```

Usage:
```
$ pictget https://i.imgur.com/qQstLQt.mp4
```

Repsonse:
```
https://pictshare.net/u0ni1m.mp4
```

---

# pasetebin.php
- URL https://pictshare.net/api/pastebin.php
- Method: POST/GET text
- Post var name: api_paste_code
- Answer: Plaintext URL to pasted bin

This API can be used to directly post text. Server responds with the URL to the bin or with an error message

### Example

Creating a new text bin that ready "Hello World"

```curl -F "api_paste_code=Hello World" https://pictshare.net/api/pastebin.php```

Answer from the server:
```https://pictshare.net/vekjy4e5rr.txt```

# info.php
- URL https://pictshare.net/api/info.php
- Method: POST/GET text
- Query var name: hash
- Answer: JSON

This API will get information about any given hash.

## Example

```curl https://pictshare.net/api/info.php?hash=9k3rbw.mp4```

Answer from the server:

```json
{
  "status": "ok",
  "hash": "9k3rbw.mp4",
  "size_bytes": 2513225,
  "size_interpreted": "2.4 MB",
  "type": "video/mp4",
  "type_interpreted": "mp4"
}
```

# base64.php
- URL https://pictshare.net/api/upload
- Query var name: base64
- Answer: JSON

## Example

Upload local image "test.jpg" to pictshare 

```(echo -n "base64="; echo -n "data:image/jpeg;base64,$(base64 -w 0 test.jpg)") | curl --data @- https://pictshare.net/api/upload```

```json
{
  "status": "ok",
  "hash": "lpl119.jpg",
  "url": "https://dev.pictshare.net/lpl119.jpg",
  "filetype": "jpeg",
  "delete_code": "z0e1mdo8szxnauspxp2f080e4wd4ycf2",
  "delete_url": "https://dev.pictshare.net/delete_z0e1mdo8szxnauspxp2f080e4wd4ycf2/lpl119.jpg"
}
```

# passthrough

Apply image modifiers to an uploaded image and get the result back directly. Nothing is stored on the server.

- URL: `https://pictshare.net/api/passthrough/image/[modifiers]`
- Method: POST (multipart)
- Body var: `file`, the image to modify
- Auth: same as upload (`uploadcode` required when `UPLOAD_CODE` is configured, `ALLOWED_SUBNET` applies)
- Answer: the modified image with status `200`. Errors are JSON: status `403` if access is denied, `400` if the image is missing or invalid

## Example

```
curl -s -F "file=@myphoto.jpg" -F "uploadcode=YOUR_UPLOAD_CODE" \
  https://pictshare.net/api/passthrough/image/400x400/forcesize/gray > result.jpg
```

# album

Create an immutable album (gallery) from a list of already-uploaded file hashes. The returned `.album` URL renders a thumbnail grid of all member files.

- URL: `https://pictshare.net/api/album`
- Method: POST
- Body var: `hashes[]` (array, one per file). All hashes must already exist on the server. Maximum 200 per album.
- Auth: same as upload (`uploadcode` required when `UPLOAD_CODE` is configured)
- Answer: JSON

Albums are immutable. To change contents, create a new album. Files are content-addressed — the album only stores hash references, not duplicates.

## Example

```
curl -s -X POST \
  -d "hashes[]=7eli4d.jpg" \
  -d "hashes[]=5e6alk.jpg" \
  https://pictshare.net/api/album
```

Answer from the server:

```json
{
  "status": "ok",
  "hash": "a3f8c1d2.album",
  "url": "https://pictshare.net/a3f8c1d2.album",
  "count": 2,
  "delete_code": "jxgat3wze8lmn9sqwxy4x32p2xm7211g",
  "delete_url": "https://pictshare.net/delete_jxgat3wze8lmn9sqwxy4x32p2xm7211g/a3f8c1d2.album"
}
```

Common errors:

- `Missing or empty hashes array` — no `hashes[]` provided
- `Too many hashes. Maximum 200 per album` — array exceeds cap
- `Invalid hash value` — non-string or sanitization-rejected entry
- `Hash not found: <h>` — one of the referenced hashes does not exist on this server

Visit the returned `url` to view the gallery. Visit the `delete_url` to delete the album (member files remain).

# update

Replace the content of an uploaded **HTML page** in place: the hash and URL stay the same, so links you've already shared keep working. Only HTML pages can be updated (see [HTML hosting](/rtfm/CONFIG.md#html-hosting-dangerous---disabled-by-default)). Images, videos and the like stay immutable because derived versions (resizes, filters, ...) are cached next to the original.

- URL: `https://pictshare.net/api/update/<hash>`
- Method: POST
- Body vars:
  - `delete_code`: the delete code returned when the page was uploaded (or the `MASTER_DELETE_CODE`)
  - `htmluploadcode`: the instance's `HTML_UPLOAD_CODE`. An update puts new script on the domain, so the delete code alone is not enough
  - the new content, either as `file` (multipart) or as `base64` (`data:text/html;base64,...`)
  - `uploadcode`: required when `UPLOAD_CODE` is configured, same as for uploads
- Answer: JSON

The new content must be HTML too, and it is checked against the naughty list like an upload. The previous version is kept on the server as `data/<hash>/previous` (one level, local only) so an admin can roll back by hand. `/api/info` shows `updated` and `revision` for pages that were updated. Pages are served with `Cache-Control: no-cache`, so browsers pick up the new version right away.

## Example

```
curl -s -X POST \
  -F "delete_code=4l0w04l4s42xddt2s5mrj1wikxz11l5z" \
  -F "htmluploadcode=YOUR_HTML_UPLOAD_CODE" \
  -F "file=@page.html" \
  https://pictshare.net/api/update/k3j9xq.html
```

Answer from the server:

```json
{
  "status": "ok",
  "hash": "k3j9xq.html",
  "url": "https://pictshare.net/k3j9xq.html",
  "updated": 1796630400,
  "revision": 2
}
```

If the new content is identical to what's stored, nothing changes and the answer contains `"unchanged": true`.

Common errors:

- `Missing hash or delete_code`
- `Hash not found`
- `Invalid delete code`
- `This file type can not be updated`: the hash isn't an HTML page
- `Upload not allowed for this content type`: HTML hosting is off or `htmluploadcode` is wrong
- `Unsupported mime type for this hash: <type>`: the new content isn't HTML
- `File is in the naughty list`
