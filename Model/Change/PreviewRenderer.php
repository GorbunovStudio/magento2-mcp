<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Change;

use Magebit\Mcp\Api\Data\ChangePreview;

/**
 * The preview for the chat, as Markdown. The store writes it because an assistant that words the preview can leave
 * out an effect.
 */
class PreviewRenderer
{
    private const LISTED_RECORDS = 5;

    /**
     * @param ChangePreview $preview
     * @return string
     */
    public function render(ChangePreview $preview): string
    {
        $blocks = ['**' . $this->escape($preview->title) . '**'];
        if ($preview->subject !== '') {
            $blocks[] = $this->escape($preview->subject);
        }
        $blocks[] = implode("\n", array_map(
            fn (array $change): string => sprintf(
                '- %s: %s → %s',
                $this->escape($change['label']),
                $this->escape($change['old']),
                $this->escape($change['new'])
            ),
            $preview->changes
        ));
        if ($preview->effects !== []) {
            $blocks[] = '**' . $this->escape($preview->effectsTitle) . '**';
            $blocks[] = implode("\n", array_map($this->effect(...), $preview->effects));
        }
        $blocks[] = $this->escape($preview->notice);

        return implode("\n\n", $blocks);
    }

    /**
     * @param array $effect
     * @phpstan-param array{text: string, records?: list<string>} $effect
     * @return string
     */
    private function effect(array $effect): string
    {
        $line = '- ' . $this->escape($effect['text']);
        $records = $effect['records'] ?? [];
        if ($records === []) {
            return $line;
        }
        $line .= ': ' . $this->escape(implode(', ', array_slice($records, 0, self::LISTED_RECORDS)));
        $more = count($records) - self::LISTED_RECORDS;

        return $more > 0 ? $line . sprintf(' and %d more', $more) : $line;
    }

    /**
     * Customer names and emails are part of the texts, so Markdown and HTML in them are shown as written. An underscore
     * inside a word formats nothing and stays readable.
     *
     * @param string $text
     * @return string
     */
    private function escape(string $text): string
    {
        $text = (string) preg_replace('/\s+/u', ' ', $text);

        return (string) preg_replace('/[\\\\`*\[\]<>#|~&]|(?<![[:alnum:]])_|_(?![[:alnum:]])/u', '\\\\$0', $text);
    }
}
