<?php
declare(strict_types=1);

namespace Darky\Tests;

use Darky\Markdown;
use PHPUnit\Framework\TestCase;

final class MarkdownTest extends TestCase
{
    public function testRendersCommonMarkdownElements(): void
    {
        $md = <<<MD
# Heading One

Paragraph with **bold**, *italic*, and `inline code`.

- Item A
- Item B

> Quoted line

```php
echo "<ok>";
```
MD;

        $html = Markdown::render($md);
        $this->assertStringContainsString('<h1>Heading One</h1>', $html);
        $this->assertStringContainsString('<strong>bold</strong>', $html);
        $this->assertStringContainsString('<em>italic</em>', $html);
        $this->assertStringContainsString('<code>inline code</code>', $html);
        $this->assertStringContainsString('<ul><li>Item A</li><li>Item B</li></ul>', $html);
        $this->assertStringContainsString('<blockquote><p>Quoted line</p></blockquote>', $html);
        $this->assertStringContainsString('&lt;ok&gt;', $html);
    }

    public function testBareMarkersDoNotStallTheParser(): void
    {
        foreach (['# ', '- ', '* ', '1. '] as $marker) {
            $html = Markdown::render("before\n{$marker}\nafter");
            $this->assertStringContainsString('before', $html);
            $this->assertStringContainsString('after', $html);
        }
    }

    public function testCodeFenceWithExtraInfoStillRendersAsCode(): void
    {
        $html = Markdown::render("```php title\n\$a = 1;\n```\n\nafter");
        $this->assertSame("<pre><code class=\"language-php\">\$a = 1;</code></pre>\n<p>after</p>", $html);
    }

    public function testEscapesRawHtmlAndBlocksJavascriptLinks(): void
    {
        $md = "<script>alert(1)</script>\n\n[Click](javascript:alert(1)) and [Safe](/?p=welcome)";
        $html = Markdown::render($md);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('href="javascript:', $html);
        $this->assertStringContainsString('<a href="/?p=welcome">Safe</a>', $html);
    }
}
