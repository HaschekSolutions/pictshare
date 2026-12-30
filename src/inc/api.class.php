<?php

class API
{
    private $url;
    public function __construct($url)
    {
        $this->url = $url;
    }

    public function act()
    {
        try {
            $this->checkPermissions();
        } catch (Exception $e) {
            return array('status' => 'err', 'reason' => $e->getMessage());
        }

        return match ($this->url[0]) {
            'passthrough' => $this->passthrough(),
            'upload' => $this->upload(),
            'delete' => $this->delete(),
            'update' => $this->update(),
            'album' => $this->createAlbum(),
            'info' => $this->info(),
            'debug' => $this->debug(),
            default => array('status' => 'err', 'reason' => 'Unknown API call', 'hint' => 'Check https://github.com/HaschekSolutions/pictshare/blob/master/rtfm/API.md for more information'),
        };
    }

    public function passthrough(){
        //nothing gets hosted here, but processing images for strangers costs CPU and RAM,
        //so the same upload restrictions apply
        try {
            $this->checkUploaderPermissions();
        } catch (Exception $e) {
            http_response_code(403);
            return array('status' => 'err', 'reason' => $e->getMessage());
        }

        $type = $this->url[1];
        array_shift($this->url); //remove the first element which is 'passthrough'
        array_shift($this->url); //remove the second element which is the type so now what's left is the modifiers
        $tmpfile = $_FILES['file']['tmp_name'] ?? false;
        if (!$tmpfile || !is_file($tmpfile))
        {
            header('HTTP/1.1 400 Bad Request');
            return array('status' => 'err', 'reason' => 'No file uploaded');
        }

        switch($type) {
            case 'image':
                //the image controller writes modified versions next to the source file, so every
                //request works in its own directory. It is removed in a shutdown function because
                //that also runs after exit() and fatal errors (eg memory limit), unlike finally
                $workdir = getTempFilePath('passthrough');
                if (!mkdir($workdir, 0700)) {
                    http_response_code(500);
                    return array('status' => 'err', 'reason' => 'Failed to create temp directory');
                }
                register_shutdown_function('rrmdir', $workdir);
                $tmp_target = $workdir . DS . 'source';
                if (!copy($tmpfile, $tmp_target)) {
                    http_response_code(500);
                    return array('status' => 'err', 'reason' => 'Failed to store temp file');
                }

                $controller = new ImageController();
                $upload = $controller->handleUpload($tmp_target, false, true); //only to validate the file
                if ($upload['status'] == 'ok') {
                    $controller->handleHash($upload['hash'], $this->url, $tmp_target);
                    exit();
                }
                else {
                    header('HTTP/1.1 400 Bad Request');
                    return $upload; //error
                }
                break;
            default:
                return array('status' => 'err', 'reason' => 'Unknown passthrough type');
        }
    }


    public function debug()
    {
        $data = array(
            'server_name' => $_SERVER['SERVER_NAME'] ?? null,
            'server_addr' => $_SERVER['SERVER_ADDR'] ?? null,
            'remote_addr' => $_SERVER['REMOTE_ADDR'] ?? null,
            'remote_port' => $_SERVER['REMOTE_PORT'] ?? null,
            'HTTP_CF_CONNECTING_IP' => $_SERVER['HTTP_CF_CONNECTING_IP'] ?? null,
            'HTTP_CLIENT_IP' => $_SERVER['HTTP_CLIENT_IP'] ?? null,
            'HTTP_X_FORWARDED_FOR' => $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null,
        );

        return $data;
    }

    public function upload()
    {
        try {
            $this->checkUploaderPermissions();
        } catch (Exception $e) {
            return array('status' => 'err', 'reason' => $e->getMessage());
        }

        //check if uploader has privided a requested hash name 
        $hash = sanatizeString(trim($_REQUEST['hash'] ?? ''));
        if ($hash === '') //none given or nothing usable left: generate a random one
            $hash = false;


        //check if we should get a file from a remote URL
        if (!empty($_REQUEST['url'])) {
            $url = trim(rawurldecode($_REQUEST['url']));
            if (!$url || !startsWith($url, 'http')) {
                addToLog(getUserIP() . " tried to get us to download a file from: " . $url . " but it is not a valid URL");
                return ['status' => 'err', 'reason' => 'Invalid URL'];
            }

            $result = fetchPublicUrl($url); //@todo: dynamic max size
            if (!$result['ok']) {
                addToLog(getUserIP() . " tried to get us to download a file from: " . $url . " but: " . $result['error']);
                return ['status' => 'err', 'reason' => $result['error']];
            }

            $tmpfile = getTempFilePath('url');
            file_put_contents($tmpfile, $result['body']);

            return $this->handleOwnTempFile($tmpfile, $hash, $url);
        }
        else if (isset($_REQUEST['base64'])) {
            $data = $_REQUEST['base64'];
            $format = $_REQUEST['format'] ?? null;

            $tmpfile = getTempFilePath('b64');

            $this->base64ToFile($data, $tmpfile);

            return $this->handleOwnTempFile($tmpfile, $hash);
        }

        if (!isset($_FILES['file']) || !is_array($_FILES['file']))
            return ['status' => 'err', 'reason' => 'No file uploaded'];
        if ($_FILES['file']["error"] == UPLOAD_ERR_OK) {
            return $this->handleFile($_FILES['file']["tmp_name"], $hash, $_FILES['file']['name']);
        } else {
            addToLog(getUserIP() . " tried to upload a file with the SHA1: " . $_FILES['file']['name'] . " (" . $_FILES['file']['type'] . ") but the upload failed with error code: " . $_FILES['file']["error"] . " (" . $this->uploadErrorMessage($_FILES['file']["error"]) . ")");
            return ['status' => 'err', 'reason' => 'Upload error: ' . $this->uploadErrorMessage($_FILES['file']["error"])];
        }
    }

    //for temp files we created ourselves (unlike PHP's upload tmp_name, nobody else cleans
    //them up): content controllers delete the file on success, so remove what is left
    //when handleFile() rejects it (duplicate, naughty list, unsupported type, ..)
    private function handleOwnTempFile($tmpfile, $hash = false, $originalname = false)
    {
        try {
            return $this->handleFile($tmpfile, $hash, $originalname);
        } finally {
            if (is_file($tmpfile))
                unlink($tmpfile);
        }
    }

    private function handleFile($tmpfile, $hash = false, $originalname = false)
    {
        //get the file type
        $size = filesize($tmpfile);
        $type = getFileMimeType($tmpfile);

        //find the controller responsible for this mime type up front, so a controller-specific
        //upload gate (eg HtmlController's separate token) can run before the sha1-dedup shortcut
        //below - otherwise identical content could be handed back as a fresh "ok" without ever
        //passing that controller's own check, just because it happens to already be stored
        $cc = null;
        foreach (loadAllContentControllers() as $ccName) {
            $instance = new $ccName();
            if ($instance->mimes && in_array($type, $instance->mimes)) {
                $cc = $instance;
                break;
            }
        }

        if ($cc && method_exists($cc, 'checkUploadAllowed') && !$cc->checkUploadAllowed())
            return ['status' => 'err', 'reason' => 'Upload not allowed for this content type'];

        //check for duplicates
        $sha1 = sha1_file($tmpfile);
        $ehash = sha1Exists($sha1);
        if ($ehash && file_exists(getDataDir() . DS . $ehash . DS . $ehash))
            return [
                'status' => 'ok',
                'hash' => $ehash,
                'filetype' => $type,
                'url' => getURL() . $ehash,
                'duplicate' => true,
            ];

        //check naughty list (previously deleted files)
        if ($this->isFileInNaughtyList($sha1)) {
            addToLog(getUserIP() . " tried to upload a file with the SHA1: " . $sha1 . " (" . $type . ", original name:" . $originalname . ") but it was previously deleted and therefore on the naughty list");
            return ['status' => 'err', 'reason' => 'File is in the naughty list'];
        }

        $answer = $cc ? $cc->handleUpload($tmpfile, $hash) : false;

        if (!$answer) {
            addToLog(getUserIP() . " tried to upload a file with the SHA1: " . $sha1 . " (" . $type . ", original name:" . $originalname . ") but the file type is not supported");
            return ['status' => 'err', 'reason' => 'Unsupported mime type: ' . $type];
        } else if (($answer['hash'] ?? null) && $answer['status'] == 'ok') {
            $delcode = getRandomString(32);
            $meta = [
                'mime' => $type,
                'size' => $size,
                'size_human' => renderSize($size),
                'original_filename' => $originalname,
                'hash' => $answer['hash'],
                'sha1' => $sha1,
                'uploaded' => time(),
                'ip' => getUserIP(),
                'useragent' => $_SERVER['HTTP_USER_AGENT'],
                'delete_code' => $delcode,
                'delete_url' => getURL() . 'delete_' . $delcode . '/' . $answer['hash'],
                'remote_port' => $_SERVER['REMOTE_PORT'] ?? null,
            ];

            addToLog(getUserIP() . " uploaded " . $answer['hash'] . " (" . $type . ")");

            updateMetaData($answer['hash'], $meta);
            addSha1($answer['hash'], $sha1);

            //upload to all configured storage controllers
            storageControllerUpload($answer['hash']);

            return [
                'status' => 'ok',
                'hash' => $answer['hash'],
                'filetype' => $type,
                'url' => getURL() . $answer['hash'],
                'delete_code' => $delcode,
                'delete_url' => getURL() . 'delete_' . $delcode . '/' . $answer['hash'],
            ];
        } else if (isset($answer['reason'])) {
            addToLog(getUserIP() . " tried to upload a file with the SHA1: " . $sha1 . " (" . $type . ", original name:" . $originalname . ") but the content controller " . get_class($cc) . " rejected it: " . $answer['reason']);
            return ['status' => 'err', 'reason' => $answer['reason']];
        } else {
            addToLog(getUserIP() . " tried to upload a file with the SHA1: " . $sha1 . " (" . $type . ", original name:" . $originalname . ") but the upload failed. Probably in the handleUpload method of the content controller " . get_class($cc));
            return ['status' => 'err', 'reason' => 'Strange error during upload'];
        }
    }



    public function info()
    {
        $hash = $this->url[1] ?? '';

        if (!$hash)
            return ['status' => 'err', 'reason' => 'Missing hash'];

        if (!isExistingHash($hash))
            return ['status' => 'err', 'reason' => 'Hash not found'];

        // meta.json also holds the delete code, uploader details (ip, useragent, ..), the
        // original filename and view stats, so only fields that are safe to show to
        // anyone who knows the hash are returned
        $public = ['mime', 'size', 'size_human', 'hash', 'sha1', 'uploaded', 'updated', 'revision', 'type', 'hashes', 'created'];

        return array_intersect_key(getMetadataOfHash($hash) ?: [], array_flip($public));
    }

    public function delete()
    {
        // URL pattern: /api/delete/{code}/{hash}
        $code = $this->url[1] ?? '';
        $hash = $this->url[2] ?? '';

        if (!$hash || !$code)
            return ['status' => 'err', 'reason' => 'Missing code or hash'];

        if (!isExistingHash($hash))
            return ['status' => 'err', 'reason' => 'Hash not found'];

        if (!isValidDeleteCode($hash, $code))
            return ['status' => 'err', 'reason' => 'Invalid delete code'];

        deleteHash($hash);
        return ['status' => 'ok', 'hash' => $hash];
    }

    /**
     * Replace the content of an existing file in place, keeping its hash/URL.
     * URL pattern: /api/update/{hash}, with delete_code plus the new content as
     * file (multipart) or base64. Only content controllers that implement
     * handleUpdate() support this (currently HTML), and they run their own upload
     * gate on top (HtmlController re-checks htmluploadcode).
     */
    public function update(): array
    {
        try {
            $this->checkUploaderPermissions();
        } catch (Exception $e) {
            return ['status' => 'err', 'reason' => $e->getMessage()];
        }

        $hash = sanatizeString(trim((string)($this->url[1] ?? '')));
        $code = $_REQUEST['delete_code'] ?? '';

        if (!$hash || !$code)
            return ['status' => 'err', 'reason' => 'Missing hash or delete_code'];

        if (!isExistingHash($hash))
            return ['status' => 'err', 'reason' => 'Hash not found'];

        if (!isValidDeleteCode($hash, $code)) {
            addToLog(getUserIP() . " tried to update $hash with an invalid delete code");
            return ['status' => 'err', 'reason' => 'Invalid delete code'];
        }

        $cc = null;
        $ext = strtolower(getExtensionOfFilename($hash));
        foreach (loadAllContentControllers() as $ccName) {
            $instance = new $ccName();
            if (in_array($ext, $instance->getRegisteredExtensions())) {
                $cc = $instance;
                break;
            }
        }
        if (!$cc || !method_exists($cc, 'handleUpdate'))
            return ['status' => 'err', 'reason' => 'This file type can not be updated'];

        if (method_exists($cc, 'checkUploadAllowed') && !$cc->checkUploadAllowed())
            return ['status' => 'err', 'reason' => 'Upload not allowed for this content type'];

        $tmpfile = getTempFilePath('upd');
        try {
            if (isset($_REQUEST['base64']))
                $this->base64ToFile($_REQUEST['base64'], $tmpfile);
            else if (isset($_FILES['file']) && is_array($_FILES['file']) && $_FILES['file']['error'] == UPLOAD_ERR_OK)
                copy($_FILES['file']['tmp_name'], $tmpfile);
            else
                return ['status' => 'err', 'reason' => 'No file uploaded'];

            if (!is_file($tmpfile) || filesize($tmpfile) === 0)
                return ['status' => 'err', 'reason' => 'Empty file'];

            $type = getFileMimeType($tmpfile);
            if (!$cc->mimes || !in_array($type, $cc->mimes))
                return ['status' => 'err', 'reason' => 'Unsupported mime type for this hash: ' . $type];

            $sha1 = sha1_file($tmpfile);
            $meta = getMetadataOfHash($hash) ?: [];
            $oldSha1 = $meta['sha1'] ?? sha1_file(getDataDir() . DS . $hash . DS . $hash);

            if ($sha1 === $oldSha1)
                return ['status' => 'ok', 'hash' => $hash, 'url' => getURL() . $hash, 'unchanged' => true];

            if ($this->isFileInNaughtyList($sha1)) {
                addToLog(getUserIP() . " tried to update $hash with the SHA1: $sha1 but it was previously deleted and therefore on the naughty list");
                return ['status' => 'err', 'reason' => 'File is in the naughty list'];
            }

            $answer = $cc->handleUpdate($tmpfile, $hash);
            if (($answer['status'] ?? 'err') !== 'ok')
                return ['status' => 'err', 'reason' => $answer['reason'] ?? 'Update failed'];

            removeSha1($hash, $oldSha1);
            addSha1($hash, $sha1);

            $size = filesize(getDataDir() . DS . $hash . DS . $hash);
            $now = time();
            $revision = (int)($meta['revision'] ?? 1) + 1;
            updateMetaData($hash, [
                'mime' => $type,
                'size' => $size,
                'size_human' => renderSize($size),
                'sha1' => $sha1,
                'updated' => $now,
                'revision' => $revision,
            ]);

            storageControllerReplace($hash);

            addToLog(getUserIP() . " updated $hash (sha1 $oldSha1 -> $sha1)");

            return [
                'status' => 'ok',
                'hash' => $hash,
                'url' => getURL() . $hash,
                'updated' => $now,
                'revision' => $revision,
            ];
        } finally {
            if (is_file($tmpfile))
                unlink($tmpfile);
        }
    }

    public function createAlbum(): array
    {
        try {
            $this->checkUploaderPermissions();
        } catch (Exception $e) {
            return ['status' => 'err', 'reason' => $e->getMessage()];
        }

        $hashes = $_REQUEST['hashes'] ?? null;
        if (!$hashes || !is_array($hashes) || count($hashes) === 0)
            return ['status' => 'err', 'reason' => 'Missing or empty hashes array'];

        if (count($hashes) > 200)
            return ['status' => 'err', 'reason' => 'Too many hashes. Maximum 200 per album'];

        $validHashes = [];
        foreach ($hashes as $h) {
            if (!is_string($h))
                return ['status' => 'err', 'reason' => 'Invalid hash value'];
            $h = sanatizeString(trim($h));
            if (!$h)
                return ['status' => 'err', 'reason' => 'Invalid hash value'];
            if (!mightBeAHash($h))
                return ['status' => 'err', 'reason' => "Invalid hash value: $h"];
            if (!isExistingHash($h))
                return ['status' => 'err', 'reason' => "Hash not found: $h"];
            $validHashes[] = $h;
        }

        $validHashes = array_values(array_unique($validHashes));

        $albumHash = getNewHash('album', 8);
        $albumDir  = getDataDir() . DS . $albumHash;

        if (!mkdir($albumDir, 0755) && !is_dir($albumDir))
            return ['status' => 'err', 'reason' => 'Failed to create album directory'];

        $meta = [
            'type'        => 'album',
            'hashes'      => $validHashes,
            'created'     => time(),
            'ip'          => getUserIP(),
            'useragent'   => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'delete_code' => $delcode = getRandomString(32),
            'delete_url'  => getURL() . 'delete_' . $delcode . '/' . $albumHash,
        ];

        updateMetaData($albumHash, $meta);
        addToLog(getUserIP() . " created album $albumHash with " . count($validHashes) . " file(s)");

        return [
            'status'      => 'ok',
            'hash'        => $albumHash,
            'url'         => getURL() . $albumHash,
            'count'       => count($validHashes),
            'delete_code' => $delcode,
            'delete_url'  => getURL() . 'delete_' . $delcode . '/' . $albumHash,
        ];
    }

    public function checkPermissions()
    {
        // check write permissions first
        if (!isFolderWritable(getDataDir()))
            throw new Exception('Data directory not writable');
        else if (!isFolderWritable(ROOT . DS . 'tmp'))
            throw new Exception('Temp directory not writable');
    }

    public function checkUploaderPermissions()
    {
        if (defined('ALLOWED_SUBNET') && !isIPAllowedBySubnet(getUserIP(), ALLOWED_SUBNET)) {
            throw new Exception('Access denied');
        } else if (defined('UPLOAD_CODE') && UPLOAD_CODE != '') {
            if (!isset($_REQUEST['uploadcode']) || $_REQUEST['uploadcode'] != UPLOAD_CODE) {
                throw new Exception('Incorrect upload code specified - Access denied');
            }
        }
    }

    public function isFileInNaughtyList($sha1)
    {
        $naughtyList = getDataDir() . DS . 'naughty.csv';
        if (!file_exists($naughtyList)) touch($naughtyList);
        $handle = fopen($naughtyList, "r");
        if ($handle) {
            while (($line = fgets($handle)) !== false) {
                if (substr($line, 0, 40) === $sha1) return true;
            }

            fclose($handle);
        }
        return false;
    }

    public function uploadErrorMessage(int $errorCode): string
    {
        switch ($errorCode) {
            case UPLOAD_ERR_OK:
                return 'There is no error, the file uploaded successfully.';
            case UPLOAD_ERR_INI_SIZE:
                return 'The uploaded file exceeds the upload_max_filesize directive in php.ini.';
            case UPLOAD_ERR_FORM_SIZE:
                return 'The uploaded file exceeds the MAX_FILE_SIZE directive specified in the HTML form.';
            case UPLOAD_ERR_PARTIAL:
                return 'The uploaded file was only partially uploaded.';
            case UPLOAD_ERR_NO_FILE:
                return 'No file was uploaded.';
            case UPLOAD_ERR_NO_TMP_DIR:
                return 'Missing a temporary folder.';
            case UPLOAD_ERR_CANT_WRITE:
                return 'Failed to write file to disk.';
            case UPLOAD_ERR_EXTENSION:
                return 'A PHP extension stopped the file upload.';
            default:
                return 'Unknown upload error.';
        }
    }

    function base64ToFile($base64_string, $output_file)
    {
        $data = explode(',', $base64_string);
        $data = $data[1];
        $data = str_replace(' ','+',$data);
        $data = base64_decode($data);
        $ifp = fopen( $output_file, 'wb' ); 
        fwrite( $ifp, $data );
        fclose( $ifp ); 
    }
}
