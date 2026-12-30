# Uploading text from the command line

[pastebinit](https://help.ubuntu.com/community/Pastebinit) only works with PictShare v2. It relied on `/api/pastebin.php`, which no longer exists in v3.

Use curl instead (requires `jq`). Put this in your `.bashrc` or `.zshrc`:

```
pictpaste () {
    curl -s -F "file=@-" https://pictshare.net/api/upload | jq -r '.url';
}
```

Usage: ```echo "hello world" | pictpaste```

If your instance sets `UPLOAD_CODE`, add `-F "uploadcode=YOUR_UPLOAD_CODE"` to the curl command.
