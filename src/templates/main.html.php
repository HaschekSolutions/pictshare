<?php
if (file_exists(ROOT . DS . 'notice.txt'))
    echo '<div class="alert alert-warning" role="alert">' . file_get_contents(ROOT . DS . 'notice.txt') . '</div>';
?>
<div class="well">
    <?php if ($forbidden === true) { ?>

        <h2>Upload forbidden</h2>

        <p>Due to configured restrictions, you are not allowed to upload files at this time</p>

    <?php } else { ?>
        <div id="uploadinfo"></div>
        <p>
            Max Upload size: <?= (int)(ini_get('upload_max_filesize')) ?>MB / File<br />
            Allowed file types: <?= htmlspecialchars(implode(', ', getUploadFiletypes())) ?>
            <?php
            if (defined('UPLOAD_CODE') && UPLOAD_CODE != ''): ?>
                <br>Upload Code: <input type="password" id="uploadcode" />
            <?php endif;
            if (defined('HTML_HOSTING_ENABLED') && HTML_HOSTING_ENABLED === true): ?>
                <br>HTML Upload Code: <input type="password" id="htmluploadcode" /> <small>(required to publish .html files - separate from the upload code above)</small>
            <?php endif; ?>
        </p>

        <ul class="nav nav-tabs" id="uploadTabs" role="tablist" style="margin-bottom: 15px;">
            <li class="nav-item" role="presentation">
                <button class="nav-link active" id="file-tab" data-bs-toggle="tab" data-bs-target="#file-pane" type="button" role="tab" aria-controls="file-pane" aria-selected="true">File Upload</button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="paste-tab" data-bs-toggle="tab" data-bs-target="#paste-pane" type="button" role="tab" aria-controls="paste-pane" aria-selected="false">Paste Text/Markdown</button>
            </li>
            <li class="nav-item" role="presentation" id="my-uploads-tab-item" style="display:none;">
                <button class="nav-link" id="my-uploads-tab" data-bs-toggle="tab" data-bs-target="#my-uploads-pane" type="button" role="tab" aria-controls="my-uploads-pane" aria-selected="false">My Uploads <span class="badge bg-secondary" id="my-uploads-count">0</span></button>
            </li>
        </ul>

        <div class="tab-content" id="uploadTabsContent">
            <div class="tab-pane fade show active" id="file-pane" role="tabpanel" aria-labelledby="file-tab" tabindex="0">
                <form class="dropzone well" id="dropzone" method="post" action="/api/upload" enctype="multipart/form-data">
                    <div class="fallback">
                        <input name="file" type="file" multiple accept="<?= htmlspecialchars(getUploadAcceptString()) ?>" />
                    </div>
                </form>
            </div>
            <div class="tab-pane fade" id="paste-pane" role="tabpanel" aria-labelledby="paste-tab" tabindex="0">
                <div class="well">
                    <div class="mb-3">
                        <textarea class="form-control" id="pasteText" rows="10" placeholder="Paste your text or Markdown here..."></textarea>
                    </div>
                    <div class="row align-items-center">
                        <div class="col-auto">
                            <select class="form-select" id="pasteType">
                                <option value="txt">Plain Text (.txt)</option>
                                <option value="md">Markdown (.md)</option>
                            </select>
                        </div>
                        <div class="col-auto">
                            <button type="button" class="btn btn-primary" id="submitPaste">Upload Paste</button>
                        </div>
                    </div>
                </div>
            </div>
            <div class="tab-pane fade" id="my-uploads-pane" role="tabpanel" aria-labelledby="my-uploads-tab" tabindex="0">
                <div class="well">
                    <div id="my-uploads-stats" class="mb-3 text-muted small"></div>
                    <div id="my-uploads-actions" class="mb-3" style="display:none;">
                        <button type="button" class="btn btn-primary btn-sm" id="my-uploads-make-album" disabled>Create Album from Selected</button>
                        <button type="button" class="btn btn-outline-danger btn-sm" id="my-uploads-clear">Clear All</button>
                    </div>
                    <div id="my-uploads-list"></div>
                </div>
            </div>
        </div>
    <?php } ?>
</div>


<h2 id="web" class="section-heading">Using PictShare <button type="button" class="btn btn-outline-primary btn-sm docs-toggle d-print-none" data-bs-toggle="collapse" data-bs-target="#using-web-documentation" aria-expanded="false" aria-controls="using-web-documentation" data-label="user documentation">Show user documentation</button></h2>

<div id="using-web-documentation" class="row collapse">
    <div class="col-6">
        <h3>Basics</h3>
        <p>
            When you upload an image you'll get a link like this:
        <pre><code class="url"><?= getURL() ?>abcef123.jpg</code></pre>
        You can modify the size of the image by adding a size parameter to the URL. For example this will render the image in 800x600:
        <pre><code class="url"><?= getURL() ?>800x600/abcef123.jpg</code></pre>
        </p>

        <p>
            If you want to force the size to really be 800x600, you can use the "forcesize" parameter. It will still keep the aspect ratio but zoom in as needed to fit the dimensions
        <pre><code class="url"><?= getURL() ?>800x600/forcesize/abcef123.jpg</code></pre>
        </p>

        <p>There are many more of these <a target="_blank" href="https://github.com/HaschekSolutions/pictshare/blob/master/rtfm/MODIFIERS.md">modifiers</a> and even <a target="_blank" href="https://github.com/HaschekSolutions/pictshare/blob/master/rtfm/IMAGEFILTERS.md">filters</a> available</p>

    </div>
</div>

<hr class="no-print border border-primary border-2 opacity-50">

<h2 id="api" class="section-heading">Using the API <button type="button" class="btn btn-outline-primary btn-sm docs-toggle d-print-none" data-bs-toggle="collapse" data-bs-target="#using-api-documentation" aria-expanded="false" aria-controls="using-api-documentation" data-label="API documentation">Show API documentation</button></h2>

<div id="using-api-documentation" class="row collapse">
    <div class="col-6">
        <h2>Basics</h2>

        <p>
            All API calls are done via GET or POST requests. The API will return JSON encoded data.
        </p>

        Base URL
        <pre><code class="url"><?= getURL() ?>api</code></pre>

    </div>

    <div class="col-6">
        <h2>Error handling</h2>
        When the status is err there will always be a field "reason" that explains what went wrong.
        <pre><code class="json">
{
  "status": "err",
  "reason": "File not a valid image"
}
                    </code></pre>

    </div>

    <div class="w-100">
        <hr />
    </div>

    <div class="col-6">
        <h2>Uploading an image</h2>

        API call
        <pre><code class="url">/upload</code></pre>

        <p>You can post a file using the POST variable <span class="badge text-bg-secondary">file</span></p>

        CURL example
        <pre><code class="bash">curl -s -F "file=@myphoto.jpg" "<?= getURL() ?>api/upload"</code></pre>

        Output
        <pre><code class="json">
{
  "status": "ok",
  "hash": "7eli4d.jpg",
  "filetype": "image/jpeg",
  "url": "http://localhost:8080/7eli4d.jpg",
  "delete_code": "jxgat3wze8lmn9sqwxy4x32p2xm7211g",
  "delete_url": "http://localhost:8080/delete_jxgat3wze8lmn9sqwxy4x32p2xm7211g/7eli4d.jpg"
}</code></pre>
    </div>
    <div class="col-6">
        <h2>Grabbing a URL</h2>

        API call
        <pre><code class="url">/upload?url=<span class="badge text-bg-secondary">url of image</span></code></pre>

        <p>You can specify a URL in the POST or GET variable <span class="badge text-bg-secondary">url</span>
            that the call will try to download and process.</p>

        CURL example
        <pre><code class="bash">curl -s "<?= getURL() ?>api/upload?url=https://pictshare.net/d2j1e1.png</code></pre>

        Output
        <pre><code class="json">
{
  "status": "ok",
  "hash": "ysj455.webp",
  "filetype": "image/webp",
  "url": "http://localhost:8080/ysj455.webp",
  "delete_code": "4l0w04l4s42xddt2s5mrj1wikxz11l5z",
  "delete_url": "http://localhost:8080/delete_4l0w04l4s42xddt2s5mrj1wikxz11l5z/ysj455.webp"
}
</code></pre>
    </div>

    <div class="w-100">
        <hr />
    </div>

    <div class="col-6">
        <h2>Uploading Base64 encoded content</h2>
        <p>It's also possible to upload supported files via Base64 strings by providing the <span class="badge text-bg-secondary">base64</span> http parameter</p>

        API call
        <pre><code class="url">/upload/?base64=<span class="badge text-bg-secondary">base64 encoded string</span></code></pre>

        CURL example
        <pre><code class="bash">(echo -n "base64="; echo -n "data:image/jpeg;base64,$(base64 -w 0 Screenshot3.jpg)") | curl --data @- <?= getURL() ?>api/upload</code></pre>

        Output
        <pre><code class="json">
{
  "status": "ok",
  "hash": "5e6alk.jpg",
  "filetype": "image/jpeg",
  "url": "http://localhost:8080/5e6alk.jpg",
  "delete_code": "7ha2b5ccvsuvdd3qdnegzb2zqa9zxb5t",
  "delete_url": "http://localhost:8080/delete_7ha2b5ccvsuvdd3qdnegzb2zqa9zxb5t/5e6alk.jpg"
}</code></pre>

    </div>
    <div class="col-6">
        <h2>On-the-fly modifications to images</h2>

        <p>You can modify images on-the-fly (without saving them to the server) by specifying additional parameters in the API call to use Pictshare to "clean up" or "normalize" images uploaded to your app. The passthrough endpoint allows you to use the normal image modifiers in the URL. It won't save the image on the Server and will respond with the modified image directly.</p>

        API call
        <pre><code class="url">/passthrough/image/[modifiers]</code></pre>

        <p>For example to force an uploaded image to 400x400 and have it grayscale you can do this:</p>

        CURL example
        <pre><code class="bash">curl -s -F "file=@myphoto.jpg" "<?= getURL() ?>api/passthrough/image/400x400/forcesize/gray" > result.jpg</code></pre>

        <?php if (defined('UPLOAD_CODE') && UPLOAD_CODE != ''): ?>
        <p><small>This server requires an upload code. Add <code>-F "uploadcode=&lt;your_code&gt;"</code> to your request.</small></p>
        <?php endif; ?>

        If the status code is anything other than "200", it will return an error message in JSON format.
        <pre><code class="json">
{
    "status": "err",
    "reason": "Not a valid image"
}</code></pre>

If the status code is "200", it will return the modified image directly.
    </div>

    <div class="w-100">
        <hr />
    </div>

    <div class="col-6">
        <h2>Creating an Album</h2>
        <p>Upload files first, then combine their hashes into an immutable gallery album.</p>

        API call
        <pre><code class="url">/album</code></pre>

        <p>POST the <span class="badge text-bg-secondary">hashes[]</span> array (one entry per file). All hashes must already exist on this server.</p>

        CURL example
        <pre><code class="bash">curl -s -X POST \
  -d "hashes[]=7eli4d.jpg" \
  -d "hashes[]=5e6alk.jpg" \
  "<?= getURL() ?>api/album"</code></pre>

        <?php if (defined('UPLOAD_CODE') && UPLOAD_CODE != ''): ?>
        <p><small>This server requires an upload code. Add <code>-d "uploadcode=&lt;your_code&gt;"</code> to your request.</small></p>
        <?php endif; ?>

        Output
        <pre><code class="json">
{
  "status": "ok",
  "hash": "a3f8c1d2.album",
  "url": "<?= getURL() ?>a3f8c1d2.album",
  "count": 2,
  "delete_code": "jxgat3wze8lmn9sqwxy4x32p2xm7211g",
  "delete_url": "<?= getURL() ?>delete_jxgat3wze8lmn9sqwxy4x32p2xm7211g/a3f8c1d2.album"
}</code></pre>
    </div>

</div>

<hr class="no-print border border-primary border-2 opacity-50">

<h2 id="mcp" class="section-heading">Using MCP (for LLMs / AI agents) <button type="button" class="btn btn-outline-primary btn-sm docs-toggle d-print-none" data-bs-toggle="collapse" data-bs-target="#using-mcp-documentation" aria-expanded="false" aria-controls="using-mcp-documentation" data-label="MCP documentation">Show MCP documentation</button></h2>

<div id="using-mcp-documentation" class="row collapse">
    <div class="col-6">
        <h2>Basics</h2>

        <p>
            PictShare has a built-in <a target="_blank" href="https://modelcontextprotocol.io">Model Context Protocol</a> server, so LLM agents (Claude Code, Claude Desktop, and any other MCP-capable client) can upload and manage files on this instance directly — no REST API glue code needed.
        </p>

        Endpoint
        <pre><code class="url">POST <?= getURL() ?>mcp</code></pre>

        <p>Transport: Streamable HTTP.</p>

        <?php if (defined('UPLOAD_CODE') && UPLOAD_CODE != ''): ?>
        <p>This instance requires an upload code. Every MCP request must send it as a bearer token:</p>
        <pre><code class="bash">Authorization: Bearer YOUR_UPLOAD_CODE</code></pre>
        <?php else: ?>
        <p>This instance has no upload code set, so the MCP endpoint is open — same as the REST API.</p>
        <?php endif; ?>
    </div>

    <div class="col-6">
        <h2>Connecting a client</h2>

        Claude Code
        <pre><code class="bash">claude mcp add --transport http pictshare <?= getURL() ?>mcp<?php if (defined('UPLOAD_CODE') && UPLOAD_CODE != ''): ?> \
  --header "Authorization: Bearer YOUR_UPLOAD_CODE"<?php endif; ?></code></pre>

        Claude Desktop / generic JSON config
        <pre><code class="json">
{
  "mcpServers": {
    "pictshare": {
      "type": "http",
      "url": "<?= getURL() ?>mcp"<?php if (defined('UPLOAD_CODE') && UPLOAD_CODE != ''): ?>,
      "headers": {
        "Authorization": "Bearer YOUR_UPLOAD_CODE"
      }<?php endif; ?>
    }
  }
}</code></pre>
    </div>

    <div class="w-100">
        <hr />
    </div>

    <div class="col-6">
        <h2>Available tools</h2>
        <p>Once connected, an agent gets these tools:</p>
        <ul>
            <li><span class="badge text-bg-secondary">upload_from_url</span> — download a public http(s) URL and store it (max 20 MB)</li>
            <li><span class="badge text-bg-secondary">upload_base64</span> — upload base64-encoded / data-URI content</li>
            <li><span class="badge text-bg-secondary">get_file_info</span> — fetch metadata for an uploaded file</li>
            <li><span class="badge text-bg-secondary">delete_file</span> — permanently delete a file using its delete code</li>
            <li><span class="badge text-bg-secondary">create_album</span> — group existing files into an immutable album (max 200 hashes)</li>
            <li><span class="badge text-bg-secondary">transform_image</span> — build a URL for an on-the-fly resized/filtered/rotated image</li>
        </ul>
        <p>Tool failures come back as MCP tool errors with the same human-readable reasons the REST API uses.</p>
    </div>

    <div class="col-6">
        <h2>Testing with curl</h2>
        <p>The endpoint speaks plain JSON-RPC 2.0, so it can be poked without an MCP client:</p>
        <pre><code class="bash"># 1. initialize — note the Mcp-Session-Id response header
curl -i -X POST <?= getURL() ?>mcp \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"curl","version":"1.0"}}}'

# 2. list tools (replace SESSION_ID with the header value from step 1)
curl -X POST <?= getURL() ?>mcp \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -H 'Mcp-Session-Id: SESSION_ID' \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{}}'</code></pre>

        <p>Full reference, including per-tool parameters and troubleshooting: <a target="_blank" href="https://github.com/HaschekSolutions/pictshare/blob/master/rtfm/MCP.md">rtfm/MCP.md</a></p>
    </div>

</div>