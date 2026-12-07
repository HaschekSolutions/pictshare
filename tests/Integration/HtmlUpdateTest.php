<?php
// tests/Integration/HtmlUpdateTest.php
require_once __DIR__ . '/../PictShareTestCase.php';

/**
 * In-place updates of hosted HTML pages via /api/update/{hash}: needs the
 * hash's delete code AND the separate html upload code, keeps the hash/URL,
 * and keeps the sha1 dedup index consistent with what the hash now serves.
 */
class HtmlUpdateTest extends PictShareTestCase
{
    protected function tearDown(): void
    {
        unset($_REQUEST['htmluploadcode'], $_REQUEST['delete_code'], $_REQUEST['base64'], $_FILES['file']);
        parent::tearDown();
    }

    private function uniqueHtml(string $label): string
    {
        return '<!DOCTYPE html><html><body>' . $label . ' ' . uniqid('', true) . '</body></html>';
    }

    /** Upload through the real API; returns the API answer (incl. delete_code) */
    private function apiUpload(string $content): array
    {
        $tmp = ROOT . DS . 'tmp' . DS . 'htmlupd_' . uniqid() . '.html';
        file_put_contents($tmp, $content);
        $_REQUEST['htmluploadcode'] = HTML_UPLOAD_CODE;
        $_FILES['file'] = ['tmp_name' => $tmp, 'name' => 'page.html', 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)];
        try {
            $result = (new API(['upload']))->act();
        } finally {
            unset($_FILES['file'], $_REQUEST['htmluploadcode']);
            if (is_file($tmp)) unlink($tmp);
        }
        $this->assertSame('ok', $result['status'], json_encode($result));
        $this->uploadedHashes[] = $result['hash'];
        return $result;
    }

    private function apiUpdate(string $hash, string $content, ?string $deleteCode, ?string $htmlCode = HTML_UPLOAD_CODE): array
    {
        if ($deleteCode !== null) $_REQUEST['delete_code'] = $deleteCode;
        if ($htmlCode !== null) $_REQUEST['htmluploadcode'] = $htmlCode;
        $_REQUEST['base64'] = 'data:text/html;base64,' . base64_encode($content);
        try {
            return (new API(['update', $hash]))->act();
        } finally {
            unset($_REQUEST['delete_code'], $_REQUEST['htmluploadcode'], $_REQUEST['base64']);
        }
    }

    private function storedContent(string $hash): string
    {
        return file_get_contents(TEST_DATA_DIR . DS . $hash . DS . $hash);
    }

    public function testUpdateReplacesContentAndKeepsHash(): void
    {
        $old = $this->uniqueHtml('old');
        $new = $this->uniqueHtml('new');
        $up = $this->apiUpload($old);

        $res = $this->apiUpdate($up['hash'], $new, $up['delete_code']);

        $this->assertSame('ok', $res['status'], json_encode($res));
        $this->assertSame($up['hash'], $res['hash']);
        $this->assertSame(2, $res['revision']);
        $this->assertSame($new, $this->storedContent($up['hash']));
        $this->assertSame($old, file_get_contents(TEST_DATA_DIR . DS . $up['hash'] . DS . 'previous'));

        $meta = getMetadataOfHash($up['hash']);
        $this->assertSame(sha1($new), $meta['sha1']);
        $this->assertSame(strlen($new), $meta['size']);
        $this->assertSame($up['delete_code'], $meta['delete_code'], 'delete code must survive an update');
        $this->assertArrayHasKey('updated', $meta);

        $output = $this->handleHashWithModifiers($up['hash'], []);
        $this->assertStringContainsString('new', $output);
    }

    public function testSecondUpdateBumpsRevision(): void
    {
        $up = $this->apiUpload($this->uniqueHtml('v1'));
        $this->apiUpdate($up['hash'], $this->uniqueHtml('v2'), $up['delete_code']);
        $res = $this->apiUpdate($up['hash'], $this->uniqueHtml('v3'), $up['delete_code']);
        $this->assertSame(3, $res['revision']);
    }

    public function testUpdateRejectsWrongDeleteCode(): void
    {
        $old = $this->uniqueHtml('old');
        $up = $this->apiUpload($old);

        $res = $this->apiUpdate($up['hash'], $this->uniqueHtml('new'), 'wrongcode');

        $this->assertSame('err', $res['status']);
        $this->assertSame($old, $this->storedContent($up['hash']));
    }

    public function testUpdateRejectsMissingDeleteCode(): void
    {
        $up = $this->apiUpload($this->uniqueHtml('old'));
        $res = $this->apiUpdate($up['hash'], $this->uniqueHtml('new'), null);
        $this->assertSame('err', $res['status']);
    }

    // a leaked delete code alone must not be enough to put new script on the domain
    public function testUpdateRejectsMissingOrWrongHtmlUploadCode(): void
    {
        $old = $this->uniqueHtml('old');
        $up = $this->apiUpload($old);

        $this->assertSame('err', $this->apiUpdate($up['hash'], $this->uniqueHtml('a'), $up['delete_code'], null)['status']);
        $this->assertSame('err', $this->apiUpdate($up['hash'], $this->uniqueHtml('b'), $up['delete_code'], 'wrong')['status']);
        $this->assertSame($old, $this->storedContent($up['hash']));
    }

    public function testUpdateRejectsNonHtmlContent(): void
    {
        $old = $this->uniqueHtml('old');
        $up = $this->apiUpload($old);

        $png = file_get_contents(__DIR__ . '/../fixtures/test.png');
        $res = $this->apiUpdate($up['hash'], $png, $up['delete_code']);

        $this->assertSame('err', $res['status']);
        $this->assertSame($old, $this->storedContent($up['hash']));
    }

    public function testUpdateRejectsNonHtmlHash(): void
    {
        $tmp = ROOT . DS . 'tmp' . DS . 'htmlupd_' . uniqid() . '.png';
        copy(__DIR__ . '/../fixtures/test.png', $tmp);
        $_FILES['file'] = ['tmp_name' => $tmp, 'name' => 'test.png', 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)];
        try {
            $img = (new API(['upload']))->act();
        } finally {
            unset($_FILES['file']);
        }
        $this->assertSame('ok', $img['status'], json_encode($img));
        $this->uploadedHashes[] = $img['hash'];
        // the png fixture may already be stored from other tests: only test hashes we own a code for
        $code = $img['delete_code'] ?? getDeleteCodeOfHash($img['hash']);

        $res = $this->apiUpdate($img['hash'], $this->uniqueHtml('x'), $code);
        $this->assertSame('err', $res['status']);
        $this->assertStringContainsString('can not be updated', $res['reason']);
    }

    public function testUpdateRejectsUnknownHash(): void
    {
        $res = $this->apiUpdate('doesnotexist.html', $this->uniqueHtml('x'), 'whatever');
        $this->assertSame('err', $res['status']);
    }

    public function testUpdateRejectsNaughtyListedContent(): void
    {
        $old = $this->uniqueHtml('old');
        $bad = $this->uniqueHtml('bad');
        $up = $this->apiUpload($old);
        file_put_contents(TEST_DATA_DIR . DS . 'naughty.csv', sha1($bad) . "\n", FILE_APPEND);

        $res = $this->apiUpdate($up['hash'], $bad, $up['delete_code']);

        $this->assertSame('err', $res['status']);
        $this->assertSame($old, $this->storedContent($up['hash']));
    }

    public function testUnchangedContentIsANoop(): void
    {
        $old = $this->uniqueHtml('same');
        $up = $this->apiUpload($old);

        $res = $this->apiUpdate($up['hash'], $old, $up['delete_code']);

        $this->assertSame('ok', $res['status']);
        $this->assertTrue($res['unchanged']);
        $this->assertArrayNotHasKey('revision', getMetadataOfHash($up['hash']));
    }

    // Regression guard: without pruning sha1.csv, re-uploading the old content would be
    // "deduplicated" onto this hash, which now serves something else
    public function testOldContentNoLongerDedupsOntoUpdatedHash(): void
    {
        $old = $this->uniqueHtml('old');
        $new = $this->uniqueHtml('new');
        $up = $this->apiUpload($old);
        $this->apiUpdate($up['hash'], $new, $up['delete_code']);

        $this->assertFalse(sha1Exists(sha1($old)));
        $this->assertSame($up['hash'], sha1Exists(sha1($new)));

        $again = $this->apiUpload($old);
        $this->assertNotSame($up['hash'], $again['hash']);
        $this->assertSame($old, $this->storedContent($again['hash']));
    }

    public function testRemoveSha1OnlyRemovesExactPair(): void
    {
        $sha = sha1(uniqid('', true));
        file_put_contents(TEST_DATA_DIR . DS . 'sha1.csv', "$sha;a.html\n$sha;b.html\n", FILE_APPEND);

        $this->assertTrue(removeSha1('a.html', $sha));
        $lines = file(TEST_DATA_DIR . DS . 'sha1.csv', FILE_IGNORE_NEW_LINES);
        $this->assertNotContains("$sha;a.html", $lines);
        $this->assertContains("$sha;b.html", $lines);
        $this->assertFalse(removeSha1('a.html', $sha));

        removeSha1('b.html', $sha);
    }

}
