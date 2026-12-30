Dropzone.autoDiscover = false;
hljs.initHighlightingOnLoad();

document.addEventListener("DOMContentLoaded", function () {
    if (document.getElementById("dropzone") != null) {
        // options must be set at construction time so the hidden file input
        // Dropzone creates gets the accept attribute (native picker filtering)
        var dropzoneOptions = { timeout: 0 };
        if (typeof maxUploadFileSize !== "undefined")
            dropzoneOptions.maxFilesize = maxUploadFileSize;
        var fallbackInput = document.querySelector("#dropzone .fallback input[type=file]");
        if (fallbackInput && fallbackInput.getAttribute("accept"))
            dropzoneOptions.acceptedFiles = fallbackInput.getAttribute("accept");
        var myDropzone = new Dropzone("#dropzone", dropzoneOptions);

        myDropzone.on("sending", function (file, xhr, formData) {
            var uploadCodeElem = document.getElementById("uploadcode");
            if (uploadCodeElem)
                formData.append("uploadcode", uploadCodeElem.value);
            var htmlUploadCodeElem = document.getElementById("htmluploadcode");
            if (htmlUploadCodeElem)
                formData.append("htmluploadcode", htmlUploadCodeElem.value);
        });

        myDropzone.on('error', function (file, response) {
            var uploadInfo = document.getElementById("uploadinfo");
            if (response == null || response == "null") {
                uploadInfo.insertAdjacentHTML("beforeend",
                    renderMessage(
                        "Error uploading " + file.name,
                        "Reason is unknown :(",
                        "danger"
                    )
                );
            } else {
                if (response.status == 'err') {
                    uploadInfo.insertAdjacentHTML("beforeend",
                        renderMessage(
                            "Error uploading " + file.name,
                            "Reason: " + response.reason,
                            "danger"
                        )
                    );
                } else {
                    uploadInfo.insertAdjacentHTML("beforeend",
                        renderMessage(
                            "Error uploading " + file.name,
                            "Reason: " + response,
                            "danger"
                        )
                    );
                }
            }
        });

        myDropzone.on("success", function (file, response) {
            console.log("raw response: " + response);
            var uploadInfo = document.getElementById("uploadinfo");
            if (response == null || response == "null") {
                uploadInfo.insertAdjacentHTML("beforeend",
                    renderMessage(
                        "Error uploading " + file.name,
                        "Reason is unknown :(",
                        "danger"
                    )
                );
            } else {
                if (response.status == 'ok') {
                    if (window.PictShareUploads) {
                        window.PictShareUploads.add({
                            hash:        response.hash,
                            url:         response.url,
                            delete_code: response.delete_code,
                            delete_url:  response.delete_url,
                            kind:        'file',
                            filetype:    response.filetype,
                            name:        file.name,
                            size:        file.size
                        });
                        if (typeof refreshMyUploads === 'function') refreshMyUploads();
                    }
                    uploadInfo.insertAdjacentHTML("beforeend",
                        renderMessage(file.name + " uploaded as <a target='_blank' href='/" + response.hash + "'>" + response.hash + "</a>", "URL: <a target='_blank' href='" + response.url + "'>" + response.url + "</a> <button class='btn btn-primary btn-sm' onClick='navigator.clipboard.writeText(\"" + response.url + "\");'>Copy URL</button> " + qrButton(response.url), "success")
                    );
                } else if (response.status == 'err') {
                    uploadInfo.insertAdjacentHTML("beforeend",
                        renderMessage(
                            "Error uploading " + file.name,
                            response.reason,
                            "danger"
                        )
                    );
                }
            }
        });

        document.onpaste = function (event) {
            var items = (event.clipboardData || event.originalEvent.clipboardData).items;
            for (var index in items) {
                var item = items[index];
                if (item.kind === 'file') {
                    myDropzone.addFile(item.getAsFile());
                }
            }
        };

        var submitPasteBtn = document.getElementById("submitPaste");
        if (submitPasteBtn) {
            submitPasteBtn.addEventListener("click", function () {
                var text = document.getElementById("pasteText").value;
                var type = document.getElementById("pasteType").value;
                var uploadCode = document.getElementById("uploadcode") ? document.getElementById("uploadcode").value : "";

                if (!text) {
                    alert("Please paste some text first");
                    return;
                }

                submitPasteBtn.disabled = true;
                submitPasteBtn.innerText = "Uploading...";

                var formData = new FormData();
                // Base64 encode the text to use the existing base64 upload API
                // We use a helper to handle UTF-8 correctly
                var base64data = "data:text/plain;base64," + btoa(unescape(encodeURIComponent(text)));
                formData.append("base64", base64data);
                formData.append("uploadcode", uploadCode);
                formData.append("format", type);
                
                fetch("/api/upload", {
                    method: "POST",
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    submitPasteBtn.disabled = false;
                    submitPasteBtn.innerText = "Upload Paste";
                    
                    var uploadInfo = document.getElementById("uploadinfo");
                    if (data.status == 'ok') {
                        if (window.PictShareUploads) {
                            window.PictShareUploads.add({
                                hash:        data.hash,
                                url:         data.url,
                                delete_code: data.delete_code,
                                delete_url:  data.delete_url,
                                kind:        'file',
                                filetype:    data.filetype,
                                name:        data.hash,
                                size:        text.length
                            });
                            if (typeof refreshMyUploads === 'function') refreshMyUploads();
                        }
                        // If user wanted MD but got TXT (or vice versa), we might want to rename it,
                        // but the current API logic determines type by content.
                        // For text/markdown, we might need to adjust src/inc/api.class.php
                        uploadInfo.insertAdjacentHTML("beforeend",
                            renderMessage("Paste uploaded as <a target='_blank' href='/" + data.hash + "'>" + data.hash + "</a>", "URL: <a target='_blank' href='" + data.url + "'>" + data.url + "</a> <button class='btn btn-primary btn-sm' onClick='navigator.clipboard.writeText(\"" + data.url + "\");'>Copy URL</button> " + qrButton(data.url), "success")
                        );
                        document.getElementById("pasteText").value = "";
                    } else {
                        uploadInfo.insertAdjacentHTML("beforeend",
                            renderMessage("Error uploading paste", data.reason || "Unknown error", "danger")
                        );
                    }
                })
                .catch(error => {
                    submitPasteBtn.disabled = false;
                    submitPasteBtn.innerText = "Upload Paste";
                    console.error("Error:", error);
                    alert("An error occurred during upload");
                });
            });
        }
    }
});

// Collapsed documentation sections on the start page: keep the button label
// in sync ("Show ..." / "Hide ...") and open the section a link points at, so
// /#api, /#mcp and /#web still lead to visible content.
document.addEventListener("DOMContentLoaded", function () {
    document.querySelectorAll(".docs-toggle").forEach(function (button) {
        const section = document.querySelector(button.getAttribute("data-bs-target"));
        if (!section) return;
        const label = button.getAttribute("data-label");
        section.addEventListener("show.bs.collapse", function () { button.textContent = "Hide " + label; });
        section.addEventListener("hide.bs.collapse", function () { button.textContent = "Show " + label; });
    });

    function openLinkedSection() {
        if (!window.location.hash || window.location.hash.length < 2) return;
        const heading = document.getElementById(window.location.hash.substring(1));
        const button = heading && heading.querySelector(".docs-toggle");
        const section = button && document.querySelector(button.getAttribute("data-bs-target"));
        if (!section || section.classList.contains("show") || typeof bootstrap === "undefined") return;
        bootstrap.Collapse.getOrCreateInstance(section, { toggle: false }).show();
    }
    openLinkedSection();
    window.addEventListener("hashchange", openLinkedSection);
});

function escapeAttr(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
}

// Button that toggles a QR code of the given URL. Works anywhere on the page
// (upload results, "My Uploads"): the click is handled by one delegated
// listener below, so no ids or inline handlers are needed and the same file
// showing up twice can't collide.
function qrButton(url) {
    return "<button type='button' class='btn btn-outline-secondary btn-sm qr-toggle' data-url='" + escapeAttr(url) + "'>Show QR code</button>";
}

document.addEventListener("click", function (e) {
    const button = e.target.closest && e.target.closest(".qr-toggle");
    if (!button || typeof QRCode === "undefined") return;

    const existing = button.parentNode.querySelector(":scope > .qr-code");
    if (existing) {
        existing.remove();
        button.textContent = "Show QR code";
        return;
    }
    const target = document.createElement("div");
    target.className = "qr-code p-2";
    button.parentNode.appendChild(target);
    new QRCode(target, { text: button.getAttribute("data-url"), width: 160, height: 160 });
    button.textContent = "Hide QR code";
});

function renderMessage(title, message, type) {
    if (!type)
        type = "danger";
    return `<div class='alert alert-${type}' role='alert'><strong>${title}</strong><br/>${message}</div>`;
}