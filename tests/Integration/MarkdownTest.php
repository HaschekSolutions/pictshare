<?php

require_once __DIR__ . '/../PictShareTestCase.php';

class MarkdownTest extends PictShareTestCase
{
    public function testMarkdownUpload(): void
    {
        $result = $this->uploadFixture('test.md');
        $this->assertEquals('ok', $result['status']);
        $this->assertStringEndsWith('.md', $result['hash']);
    }

    public function testMarkdownRendering(): void
    {
        $upload = $this->uploadFixture('test.md');
        $hash = $upload['hash'];

        $output = $this->handleHashWithModifiers($hash, []);
        
        $this->assertStringContainsString('<h1>Test Markdown</h1>', $output);
        $this->assertStringContainsString('<strong>test</strong>', $output);
        $this->assertStringContainsString('<li>Item 1</li>', $output);
        $this->assertStringContainsString('<a href="https://example.com">Link</a>', $output);
    }

    // GHSA-7pcm-9wcg-63qw
    public function testMarkdownRenderingDoesNotExecuteEmbeddedScript(): void
    {
        $hash = $this->uploadFixture('test.md')['hash'];
        file_put_contents(TEST_DATA_DIR . DS . $hash . DS . $hash, implode("\n\n", [
            '# Title',
            '<script>alert("xss")</script>',
            'inline <img src=x onerror=alert("xss")> html',
            '[link](javascript:alert(1))',
            '![image](javascript:alert(2))',
            '[breakout](https://example.com/"onmouseover="alert(3))',
            '[safe](https://example.com/page)',
        ]));

        $dom = new DOMDocument();
        @$dom->loadHTML($this->handleHashWithModifiers($hash, []));
        $xpath = new DOMXPath($dom);
        $body = '//div[@class="markdown-body"]';

        $this->assertSame(1, $xpath->query("$body/h1")->length);
        $this->assertSame(1, $xpath->query("$body//a[@href='https://example.com/page']")->length);
        $this->assertSame(0, $xpath->query("$body//script")->length);
        $this->assertSame(0, $xpath->query("$body//@*[starts-with(name(), 'on')]")->length);
        $this->assertSame(0, $xpath->query("$body//@*[starts-with(., 'javascript:')]")->length);
        // still shown, just as text
        $this->assertStringContainsString('<script>alert("xss")</script>', $xpath->query($body)->item(0)->textContent);
    }

    public function testMarkdownRawRendering(): void
    {
        $upload = $this->uploadFixture('test.md');
        $hash = $upload['hash'];

        $output = $this->handleHashWithModifiers($hash, ['raw']);
        
        $this->assertStringContainsString('# Test Markdown', $output);
        $this->assertStringNotContainsString('<h1>', $output);
    }
}
