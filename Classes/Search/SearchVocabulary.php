<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Search;

/**
 * Synonyms and stop words of the product search (site settings commerce.search.synonyms / .stopWords), parsed into
 * Meilisearch index settings per language.
 *
 * Synonyms, one rule per line:
 *   Mühle, Grinder, Kaffeemühle     – all mean the same (each finds the others)
 *   Barista => Profi, Gastro        – one way: "Barista" also finds "Profi" and "Gastro", not the other way round
 * Stop words: separated by comma or line break.
 * A line may start with a language code ("en: mug, cup") – it then only applies to that language's index; lines
 * without a code apply to every language. "#" starts a comment line.
 */
final class SearchVocabulary
{
    /** @return array<string, list<string>> word => words it also finds (Meilisearch "synonyms") */
    public static function synonyms(string $text, string $languageCode): array
    {
        $result = [];
        foreach (self::lines($text, $languageCode) as $line) {
            if (str_contains($line, '=>')) {
                [$from, $to] = array_map('trim', explode('=>', $line, 2));
                $from = self::word($from);
                $targets = self::words($to);
                if ($from !== '' && $targets !== []) {
                    $result[$from] = array_values(array_unique([...($result[$from] ?? []), ...array_diff($targets, [$from])]));
                }
                continue;
            }
            $group = self::words($line);
            if (count($group) < 2) {
                continue;
            }
            foreach ($group as $word) {
                $result[$word] = array_values(array_unique([...($result[$word] ?? []), ...array_diff($group, [$word])]));
            }
        }
        ksort($result);
        return $result;
    }

    /** @return list<string> */
    public static function stopWords(string $text, string $languageCode): array
    {
        $words = [];
        foreach (self::lines($text, $languageCode) as $line) {
            $words = [...$words, ...self::words($line)];
        }
        $words = array_values(array_unique($words));
        sort($words);
        return $words;
    }

    /** @return list<string> the lines that apply to this language, without the code prefix */
    private static function lines(string $text, string $languageCode): array
    {
        $languageCode = strtolower(substr($languageCode, 0, 2));
        $lines = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (preg_match('/^([a-z]{2}):\s*(.*)$/i', $line, $m) === 1) {
                if (strtolower($m[1]) !== $languageCode) {
                    continue;
                }
                $line = trim($m[2]);
            }
            $lines[] = $line;
        }
        return $lines;
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        return array_values(array_unique(array_filter(array_map(self::word(...), preg_split('/[,;]/', $text) ?: []), static fn(string $w) => $w !== '')));
    }

    /** lower case like the index matches, at most 100 characters (Meilisearch is case-insensitive anyway) */
    private static function word(string $word): string
    {
        return mb_substr(mb_strtolower(trim($word)), 0, 100);
    }
}
