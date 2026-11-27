<?php

namespace App\Diagrams;

use App\Media\GitHubMetadata;
use App\Models\Document;
use App\Models\Repository;
use Illuminate\Support\Str;

/**
 * The one line that describes the system in the context diagram, from the first of:
 *
 * 1. the description GitHub shows for the repository (GitHubMetadata: one cached request to the public API;
 *    off when config gitchronicle.diagrams.github_description is false, as in the tests);
 * 2. the first sentence of the "What the project does" section of the generated overview page;
 * 3. nothing.
 *
 * A candidate that is a row of links, badges or "|"-separated items is never used: many READMEs start with a
 * row of language links ("[Українська] | [česky] | [中文] | …"), and that row says nothing about the system.
 */
final class SystemDescription
{
    /**
     * The longest description, in characters.
     */
    public const MAX_LENGTH = 220;

    /**
     * The overview section the description is taken from.
     */
    private const OVERVIEW_SECTION = 'What the project does';

    /**
     * Create the reader.
     */
    public function __construct(private GitHubMetadata $gitHub) {}

    /**
     * The description of the system, or null when nothing describes it in words.
     */
    public function for(Repository $repository): ?string
    {
        $fromGitHub = config('gitchronicle.diagrams.github_description', true) ? ($this->gitHub->for($repository)['description'] ?? null) : null;

        foreach ([$fromGitHub, self::overviewSentence($repository)] as $candidate) {
            $text = is_string($candidate) ? self::plainText($candidate) : '';

            if ($text !== '' && ! self::isLinkRow($candidate) && ! self::isLinkRow($text)) {
                return Str::limit($text, self::MAX_LENGTH, '…', preserveWords: true);
            }
        }

        return null;
    }

    /**
     * Whether a text is a row of links, badges or short "|"-separated items rather than a sentence:
     * - three or more items separated by "|", "•" or "·", most of them one to three words long; or
     * - two or more links, bracketed items or badges with fewer than four other words around them.
     */
    public static function isLinkRow(string $text): bool
    {
        $text = str_replace('\\', '', $text);
        $items = array_values(array_filter(array_map(trim(...), preg_split('/\s*[|•·]\s*/u', $text) ?: []), fn (string $item): bool => $item !== ''));

        if (count($items) >= 3) {
            $short = array_filter($items, fn (string $item): bool => count(preg_split('/\s+/u', $item) ?: []) <= 3);

            if (count($short) * 3 >= count($items) * 2) {
                return true;
            }
        }

        $links = preg_match_all('/!?\[[^\]]*\](?:\([^)]*\))?|https?:\/\/\S+/u', $text);
        $rest = (string) preg_replace('/!?\[[^\]]*\](?:\([^)]*\))?|https?:\/\/\S+|[|•·,;]/u', ' ', $text);
        $words = preg_match_all('/\p{L}[\p{L}\p{N}\'’-]*/u', $rest);

        return $links >= 2 && $words < 4;
    }

    /**
     * The first sentence of the overview's "What the project does", or null. The overview written without
     * AI quotes the README ("From README.md: “…”"): the quoted text is taken, and its own notes ("has no
     * README", "has no description paragraph") are not descriptions.
     */
    public static function overviewSentence(Repository $repository): ?string
    {
        $markdown = Document::whereBelongsTo($repository)->where('slug', Document::OVERVIEW)->value('markdown');

        if (! is_string($markdown) || preg_match('/^##\s*'.preg_quote(self::OVERVIEW_SECTION, '/').'\s*$(.*?)(?=^##\s|\z)/msi', $markdown, $section) !== 1) {
            return null;
        }

        foreach (preg_split('/\R\s*\R/', trim($section[1])) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);

            if ($paragraph === '' || preg_match('/^([#>|*-]|\d+\.|```)/', $paragraph) === 1) {
                continue;
            }

            if (preg_match('/^From .+?:\s*“(.+)”\s*$/su', $paragraph, $quote) === 1) {
                $paragraph = $quote[1];
            } elseif (preg_match('/^The repository has no README|has no description paragraph\.$/', $paragraph) === 1) {
                return null;
            }

            $text = self::plainText($paragraph);

            return $text === '' ? null : preg_split('/(?<=[.!?])\s+(?=[\p{Lu}\p{N}])/u', $text, 2)[0];
        }

        return null;
    }

    /**
     * Markdown made plain: "[text](url)" → "text", no backticks, bold or escapes, one line.
     */
    private static function plainText(string $text): string
    {
        $text = (string) preg_replace('/(?<!!)\[([^\]]*)\]\([^)]*\)/', '$1', $text);
        $text = str_replace(['**', '__', '`'], '', $text);
        $text = (string) preg_replace('/\\\\([\\\\`*_{}\[\]()#+\-.!|])/', '$1', $text);

        return Str::squish(strip_tags($text));
    }
}
