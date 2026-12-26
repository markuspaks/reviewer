<?php

namespace Tests\Unit;

use App\Support\MarkdownToAdf;
use PHPUnit\Framework\TestCase;

class MarkdownToAdfTest extends TestCase
{
    public function test_blocks_become_jira_blocks(): void
    {
        $text = fn(string $text) => [['type' => 'text', 'text' => $text]];

        $this->assertSame([
            ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => $text('Title')],
            ['type' => 'orderedList', 'attrs' => ['order' => 3], 'content' => [
                ['type' => 'listItem', 'content' => [
                    ['type' => 'paragraph', 'content' => $text('first')],
                    ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => $text('inner')]]]]],
                ]],
            ]],
            ['type' => 'blockquote', 'content' => [['type' => 'paragraph', 'content' => $text('quoted')]]],
            ['type' => 'codeBlock', 'attrs' => ['language' => 'php'], 'content' => $text("echo 1;\necho 2;")],
            ['type' => 'rule'],
            ['type' => 'paragraph', 'content' => $text('0')],
        ], MarkdownToAdf::convert("## Title\n\n3. first\n   - inner\n\n> quoted\n\n```php\necho 1;\necho 2;\n```\n\n---\n\n0")['content']);
    }

    public function test_inline_styles_become_marks_and_line_breaks_are_kept(): void
    {
        $this->assertSame([['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'bold ', 'marks' => [['type' => 'strong']]],
            ['type' => 'text', 'text' => 'both', 'marks' => [['type' => 'strong'], ['type' => 'em']]],
            ['type' => 'text', 'text' => ' '],
            ['type' => 'text', 'text' => 'gone', 'marks' => [['type' => 'strike']]],
            ['type' => 'text', 'text' => ' '],
            ['type' => 'text', 'text' => 'docs', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://example.com/a']]]],
            ['type' => 'hardBreak'],
            ['type' => 'text', 'text' => 'next'],
            ['type' => 'text', 'text' => ' '],
            ['type' => 'text', 'text' => 'line'],
        ]]], MarkdownToAdf::convert("**bold _both_** ~~gone~~ [docs](https://example.com/a)  \nnext\nline")['content']);
    }

    public function test_what_jira_refuses_inside_a_list_or_quote_keeps_its_text(): void
    {
        $this->assertSame([
            ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Heading', 'marks' => [['type' => 'strong']]]]],
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'quoted']]],
            ]]]],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'bold code', 'marks' => [['type' => 'code']]]]],
        ], MarkdownToAdf::convert("- # Heading\n\n  > quoted\n\n**`bold code`**")['content']);
    }
}
