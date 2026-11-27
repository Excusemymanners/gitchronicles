<?php

namespace App\Diagrams;

/**
 * Reads the part of YAML a docker-compose file uses into nested arrays: "key: value" and "key:" maps by
 * indentation, "- item" lists (also "- key: value" items, as one-key maps) and inline lists ("[a, b]").
 * Comments, quotes and empty lines are dropped. Anchors, multi-line strings and flow maps are not read:
 * their keys simply give nothing. Enough to find the services, their images, build folders, depends_on,
 * networks and environment, without a YAML library.
 */
final class ComposeFile
{
    /**
     * The file as nested arrays.
     *
     * @return array<string, mixed>
     */
    public static function parse(string $yaml): array
    {
        $root = [];
        // The open containers, deepest last: [indentation of their children, reference to the array].
        $stack = [[-1, &$root]];

        foreach (preg_split('/\R/', $yaml) ?: [] as $line) {
            $line = (string) preg_replace('/(^|\s)#.*$/', '', $line);

            if (trim($line) === '' || trim($line) === '---') {
                continue;
            }

            $indent = strlen($line) - strlen(ltrim($line));
            $text = trim($line);

            while (count($stack) > 1 && $indent <= $stack[count($stack) - 1][0]) {
                array_pop($stack);
            }

            $parent = &$stack[count($stack) - 1][1];

            if (str_starts_with($text, '- ') || $text === '-') {
                $item = trim(substr($text, 1));

                if (preg_match('/\A([\w.\/-]+):\s+(.+)\z/', $item, $pair) === 1) {
                    $parent[] = [$pair[1] => self::scalar($pair[2])];
                } else {
                    $parent[] = self::scalar($item);
                }

                unset($parent);

                continue;
            }

            if (preg_match('/\A["\']?([^"\':]+)["\']?:(?:\s+(.*))?\z/', $text, $pair) !== 1) {
                unset($parent);

                continue;
            }

            $key = trim($pair[1]);
            $value = trim($pair[2] ?? '');

            if ($value === '' || $value === '|' || $value === '>') {
                $parent[$key] = [];
                $stack[] = [$indent, &$parent[$key]];
            } else {
                $parent[$key] = self::scalar($value);
            }

            unset($parent);
        }

        return $root;
    }

    /**
     * A value without quotes; an inline list ("[a, b]") as a list.
     *
     * @return string|list<string>
     */
    private static function scalar(string $value): string|array
    {
        $value = trim($value);

        if (str_starts_with($value, '[') && str_ends_with($value, ']')) {
            return array_values(array_filter(array_map(fn (string $item): string => trim($item, " \t\"'"), explode(',', substr($value, 1, -1))), fn (string $item): bool => $item !== ''));
        }

        return trim($value, "\"'");
    }
}
