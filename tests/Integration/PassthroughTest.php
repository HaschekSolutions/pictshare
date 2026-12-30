<?php
// tests/Integration/PassthroughTest.php
// GHSA-fhwp-jwmr-mp54: passthrough skipped the upload restrictions and left files behind
require_once __DIR__ . '/../PictShareTestCase.php';

class PassthroughTest extends PictShareTestCase
{
    private string $tmpdir;

    protected function setUp(): void
    {
        parent::setUp();
        // private system temp dir, so files left next to the upload are noticed too
        $this->tmpdir = sys_get_temp_dir() . DS . 'pictshare_pt_' . bin2hex(random_bytes(8));
        mkdir($this->tmpdir . DS . 'pictshare_test_data', 0777, true);
    }

    protected function tearDown(): void
    {
        rrmdir($this->tmpdir);
        parent::tearDown();
    }

    private function passthrough(array $job): array
    {
        $job += ['constants' => [], 'request' => [], 'fixture' => 'test.jpg', 'url' => ['passthrough', 'image', '50x50', 'gray']];
        $proc = proc_open(
            [PHP_BINARY, '-d', 'sys_temp_dir=' . $this->tmpdir, '-d', 'display_errors=0', __DIR__ . '/../Support/passthrough_runner.php', json_encode($job)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $body = stream_get_contents($pipes[1]);
        $err  = stream_get_contents($pipes[2]);
        proc_close($proc);

        $this->assertMatchesRegularExpression('/status=\d+/', $err, $body);
        preg_match('/status=(\d+)/', $err, $m);
        return [(int)$m[1], $body];
    }

    private function assertNothingLeftBehind(): void
    {
        $this->assertSame([], glob(ROOT . DS . 'tmp' . DS . 'passthrough_*'));
        $this->assertSame(['pictshare_test_data'], array_values(array_diff(scandir($this->tmpdir), ['.', '..'])));
        $this->assertSame([], glob($this->tmpdir . DS . 'pictshare_test_data' . DS . '*', GLOB_ONLYDIR));
    }

    private function assertDenied(array $response, string $reason): void
    {
        [$status, $body] = $response;
        $this->assertSame(403, $status);
        $this->assertSame(['status' => 'err', 'reason' => $reason], json_decode($body, true));
        $this->assertNothingLeftBehind();
    }

    private function assertResized(array $response): void
    {
        [$status, $body] = $response;
        $this->assertSame(200, $status);
        $size = getimagesizefromstring($body);
        $this->assertNotFalse($size);
        $this->assertSame([50, 37], [$size[0], $size[1]]);
        $this->assertNothingLeftBehind();
    }

    public function testRejectsMissingUploadCode(): void
    {
        $this->assertDenied($this->passthrough(['constants' => ['UPLOAD_CODE' => 'secret']]),
            'Incorrect upload code specified - Access denied');
    }

    public function testRejectsWrongUploadCode(): void
    {
        $this->assertDenied($this->passthrough(['constants' => ['UPLOAD_CODE' => 'secret'], 'request' => ['uploadcode' => 'nope']]),
            'Incorrect upload code specified - Access denied');
    }

    public function testRejectsClientOutsideAllowedSubnet(): void
    {
        $this->assertDenied($this->passthrough(['constants' => ['ALLOWED_SUBNET' => '10.99.99.0/24']]), 'Access denied');
    }

    public function testAcceptsCorrectUploadCode(): void
    {
        $this->assertResized($this->passthrough(['constants' => ['UPLOAD_CODE' => 'secret'], 'request' => ['uploadcode' => 'secret']]));
    }

    public function testStaysOpenWithoutRestrictions(): void
    {
        $this->assertResized($this->passthrough(['constants' => ['UPLOAD_CODE' => '', 'ALLOWED_SUBNET' => '']]));
    }

    public function testInvalidImageLeavesNothingBehind(): void
    {
        [$status, $body] = $this->passthrough(['fixture' => 'test.txt']);
        $this->assertSame(400, $status);
        $this->assertSame('err', json_decode($body, true)['status']);
        $this->assertNothingLeftBehind();
    }

    public function testFatalErrorLeavesNothingBehind(): void
    {
        [, $body] = $this->passthrough(['memory_limit' => '32M', 'url' => ['passthrough', 'image', '20000']]);
        $this->assertFalse(@getimagesizefromstring($body));
        $this->assertNothingLeftBehind();
    }
}
