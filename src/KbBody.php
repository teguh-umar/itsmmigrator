<?php

namespace GlpiPlugin\Itsmmigrator;

/**
 * Inline images of a knowledge-base article body (pure helpers, no GLPI).
 *
 * A source article shows its pictures with <img src="https://..."> links to the source's own storage. Those links die
 * when the source is shut down, so the writer copies each picture into a GLPI Document and points the src at it.
 */
final class KbBody
{
    /**
     * The absolute http(s) image links of $html, each once, in order of appearance. Links that already point at GLPI
     * ($glpiBase, e.g. "https://glpi.example.test") and data: URIs are left out.
     *
     * @return list<string>
     */
    public static function externalImages(string $html, string $glpiBase = ''): array
    {
        if (!preg_match_all('/<img\b[^>]*?\bsrc\s*=\s*(["\'])(.*?)\1/is', $html, $m)) {
            return [];
        }
        $base = rtrim(strtolower(trim($glpiBase)), '/');
        $out  = [];
        foreach ($m[2] as $raw) {
            $url = html_entity_decode(trim($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!preg_match('#^https?://#i', $url)) {
                continue;
            }
            if ($base !== '' && str_starts_with(strtolower($url), $base . '/')) {
                continue;
            }
            if (!in_array($url, $out, true)) {
                $out[] = $url;
            }
        }
        return $out;
    }

    /**
     * Replace image links: every <img src> equal to a key of $map gets the value. Other attributes and every other link
     * stay as they are.
     *
     * @param array<string,string> $map source URL => new src
     */
    public static function replaceImages(string $html, array $map): string
    {
        if ($map === []) {
            return $html;
        }
        return (string) preg_replace_callback('/(<img\b[^>]*?\bsrc\s*=\s*)(["\'])(.*?)\2/is', static function (array $m) use ($map): string {
            $url = html_entity_decode(trim($m[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!isset($map[$url])) {
                return $m[0];
            }
            return $m[1] . $m[2] . htmlspecialchars($map[$url], ENT_QUOTES) . $m[2];
        }, $html);
    }

    /** A file name for a picture link: the last path segment without the query, or "image" when there is none. */
    public static function fileName(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $name = rawurldecode(basename($path));
        $name = preg_replace('/[^\pL\pN._ -]+/u', '_', $name) ?? '';
        $name = trim($name, ' ._');
        if ($name === '') {
            return 'image';
        }
        // The last 120 characters (keeps the extension); /u so a multibyte character is never cut.
        return preg_match('/(.{1,120})$/us', $name, $m) ? $m[1] : $name;
    }

    /** The map id of one inline picture: stable for the same link in the same article. */
    public static function imageSrcId(string $articleSrcId, string $url): string
    {
        return 'kbimg:' . $articleSrcId . ':' . substr(sha1($url), 0, 16);
    }
}
