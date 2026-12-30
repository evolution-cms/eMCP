<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Support;

/**
 * Masks credentials in free text (log entries, error reports) before it leaves the site.
 * Best effort: it knows common spellings, not every secret a log may hold. Redactor masks by array key.
 *
 * @since 0.3.0
 */
final class SecretText
{
    private const MASK = '[redacted]';

    private const NAMES = '(?:[a-z0-9]+[_-])*(?:pass(?:word|wd|phrase)?|pwd|cachepwd|(?:access|refresh|auth|csrf|id)?_?token|jwt'
        . '|(?:client_?)?secret|(?:api|private|access|secret)[_-]?key|signature|session_?id|phpsessid)';

    public static function mask(string $text): string
    {
        $masked = preg_replace(
            [
                '~\b([a-z][a-z0-9+.-]*://)[^/\s@"\'<>]+(?=@)~i',
                '~\b((?:set-)?cookie["\']?\s*(?:=>|[:=])\s*)[^\r\n]+~i',
                '~\b(authorization["\']?\s*(?:=>|[:=])\s*["\']?)(?:(?:bearer|basic|digest)\s+)?[^\s"\'&]+~i',
                '~\b(bearer\s+)[^\s"\'&,;)]+~i',
                '~(?<![a-z0-9])(' . self::NAMES . '["\'`\]]*\s*(?:=>|[:=])\s*)(?:"(?:[^"\\\\]|\\\\.)*+"|\'(?:[^\'\\\\]|\\\\.)*+\'|[^\s&,;)"\'<>]+)~i',
                // Values that are secrets whatever they are called: password hashes, JWTs, vendor keys.
                '~()\$2[abxy]\$\d\d\$[./A-Za-z0-9]{53}~',
                '~()\$[PH]\$[./A-Za-z0-9]{31}~',
                '~()\$argon2i?d?\$[^\s"\'<>)]+~',
                '~()\beyJ[\w-]{8,}\.[\w-]+\.[\w-]*~',
                '~()\b(?:emcp_|gh[pousr]_|github_pat_|sk[-_]|rk_|pk_|xox[abprs]-)[\w-]{16,}~',
            ],
            '$1' . self::MASK,
            $text
        );

        // A pattern that gives up must not let the text through unmasked.
        return $masked ?? self::MASK;
    }

    /** Readable text of an HTML report, one table row or block per line. */
    public static function fromHtml(string $html): string
    {
        $text = preg_replace(
            ['~<(script|style)\b.*?</\1\s*>~is', '~<!--.*?-->~s', '~</t[dh]>\s*(?=<t[dh]\b)~i', '~<br\s*/?>|</(?:p|div|tr|li|pre|table|h[1-6])>~i'],
            ['', '', ': ', "\n"],
            $html
        );
        $text = html_entity_decode(strip_tags($text ?? $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace(['~[ \t]+~', '~ ?\R[ \t\r\n]*~'], [' ', "\n"], $text) ?? $text;

        return trim($text);
    }
}
