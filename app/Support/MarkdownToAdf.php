<?php

namespace App\Support;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
use League\CommonMark\Extension\Strikethrough\Strikethrough;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Node;
use League\CommonMark\Node\StringContainerInterface;
use League\CommonMark\Parser\MarkdownParser;

/**
 * Converts Markdown to Jira rich text (Atlassian Document Format), for comments that agents write.
 * Headings, lists, quotes, code, rules, bold, italic, strikethrough and links are kept; anything else keeps its text.
 */
class MarkdownToAdf
{
    public static function convert(string $markdown): array
    {
        $environment = new Environment();
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new StrikethroughExtension());
        $document = (new MarkdownParser($environment))->parse($markdown);

        return ['type' => 'doc', 'version' => 1, 'content' => (new static())->blocks($document, false)];
    }

    /**
     * @param bool $nested inside a list item or a quote, where Jira takes only paragraphs, lists and code
     */
    protected function blocks(Node $parent, bool $nested): array
    {
        $blocks = [];
        foreach ($parent->children() as $node) {
            array_push($blocks, ...$this->block($node, $nested));
        }

        return $blocks;
    }

    protected function block(Node $node, bool $nested): array
    {
        return match (true) {
            $node instanceof Paragraph => $this->paragraph($this->inlines($node)),
            $node instanceof Heading => $nested
                ? $this->paragraph($this->inlines($node, [['type' => 'strong']]))
                : [['type' => 'heading', 'attrs' => ['level' => $node->getLevel()], 'content' => $this->inlines($node)]],
            $node instanceof FencedCode, $node instanceof IndentedCode => [array_filter([
                'type' => 'codeBlock',
                'attrs' => $node instanceof FencedCode && ($node->getInfoWords()[0] ?? '') !== '' ? ['language' => $node->getInfoWords()[0]] : null,
                'content' => $this->text(rtrim($node->getLiteral(), "\n")),
            ])],
            $node instanceof BlockQuote => $nested
                ? $this->blocks($node, true)
                : [['type' => 'blockquote', 'content' => $this->blocks($node, true) ?: $this->paragraph([])]],
            $node instanceof ListBlock => [array_filter([
                'type' => $node->getListData()->type === ListBlock::TYPE_ORDERED ? 'orderedList' : 'bulletList',
                'attrs' => $node->getListData()->type === ListBlock::TYPE_ORDERED ? ['order' => $node->getListData()->start ?? 1] : null,
                'content' => array_map(
                    fn(Node $item) => ['type' => 'listItem', 'content' => $this->blocks($item, true) ?: $this->paragraph([])],
                    array_values(array_filter($node->children(), fn(Node $item) => $item instanceof ListItem)),
                ),
            ])],
            $node instanceof ThematicBreak => $nested ? [] : [['type' => 'rule']],
            $node instanceof StringContainerInterface => $this->paragraph($this->text($node->getLiteral())),
            default => $this->blocks($node, $nested),
        };
    }

    protected function paragraph(array $inlines): array
    {
        return [array_filter(['type' => 'paragraph', 'content' => $inlines])];
    }

    /**
     * @param array $marks the marks (bold, link, ...) of the surrounding nodes
     */
    protected function inlines(Node $parent, array $marks = []): array
    {
        $inlines = [];
        foreach ($parent->children() as $node) {
            array_push($inlines, ...match (true) {
                $node instanceof Strong => $this->inlines($node, [...$marks, ['type' => 'strong']]),
                $node instanceof Emphasis => $this->inlines($node, [...$marks, ['type' => 'em']]),
                $node instanceof Strikethrough => $this->inlines($node, [...$marks, ['type' => 'strike']]),
                $node instanceof Link => $this->inlines($node, [...$marks, ['type' => 'link', 'attrs' => ['href' => $node->getUrl()]]]),
                $node instanceof Image => $this->inlines($node, [...$marks, ['type' => 'link', 'attrs' => ['href' => $node->getUrl()]]]),
                // Jira allows code together with a link only.
                $node instanceof Code => $this->text($node->getLiteral(), [...array_filter($marks, fn(array $mark) => $mark['type'] === 'link'), ['type' => 'code']]),
                $node instanceof Newline => $node->getType() === Newline::HARDBREAK ? [['type' => 'hardBreak']] : $this->text(' ', $marks),
                $node instanceof StringContainerInterface => $this->text($node->getLiteral(), $marks),
                default => $this->inlines($node, $marks),
            });
        }

        return $inlines;
    }

    protected function text(string $text, array $marks = []): array
    {
        // One mark of a type: bold inside bold is still bold.
        $marks = array_values(array_column($marks, null, 'type'));

        return $text === '' ? [] : [['type' => 'text', 'text' => $text] + ($marks ? ['marks' => $marks] : [])];
    }
}
