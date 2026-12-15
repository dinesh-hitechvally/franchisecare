<?php

namespace App\Services\Scrape;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Pulls contact details out of one web page: email addresses (mailto links, plain text, "name [at] site [dot] com"), phone numbers
 * (tel: links, and numbers written after a word like "phone" or "call"), and names (schema.org Person data and the text of mailto links).
 * It is careful rather than greedy: a wrong person in People is worse than a missed one.
 */
class PageExtractor
{
    protected const EMAIL = '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)*\.[A-Za-z]{2,}/';

    /** Things that look like addresses but are file names or placeholders. */
    protected const NOT_EMAILS = '/\.(png|jpe?g|gif|svg|webp|avif|css|js|ico|woff2?|ttf|map)$|^(you|your|name|user|email|username|example|test|someone|yourname|firstname|lastname)@|@(example|domain|email|test|sentry|wixpress|sentry-next)\.|@\d+x\.|@2x/i';

    /**
     * @return array{people: list<array{name: ?string, email: ?string, phone: ?string}>, emails: list<string>, phones: list<string>, names: array<string, string>, links: list<array{href: string, text: string}>}
     */
    public static function extract(string $html, string $pageUrl): array
    {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($dom);

        $emails = [];   // address => name from the link text, if any
        $phones = [];
        $people = [];
        $links = [];

        // schema.org data: the most trustworthy place to find a person with their details together
        foreach ($xpath->query('//script[@type="application/ld+json"]') ?: [] as $script) {
            self::fromJsonLd(json_decode(trim($script->textContent), true), $people, $emails, $phones);
        }

        // links: mailto and tel are written on purpose, so they are reliable; the rest are candidates to read next
        foreach ($xpath->query('//a[@href]') ?: [] as $a) {
            /** @var DOMElement $a */
            $href = trim($a->getAttribute('href'));
            $text = trim(preg_replace('/\s+/', ' ', $a->textContent));
            if (stripos($href, 'mailto:') === 0) {
                $email = self::cleanEmail(rawurldecode(explode('?', substr($href, 7))[0]));
                if ($email) {
                    $emails[$email] ??= self::asName($text);
                }
            } elseif (stripos($href, 'tel:') === 0) {
                $phone = self::cleanPhone(rawurldecode(substr($href, 4)));
                if ($phone) {
                    $phones[$phone] = true;
                }
            } elseif ($href !== '' && ! str_starts_with($href, '#') && ! preg_match('/^(javascript|data|sms|whatsapp):/i', $href)) {
                $links[] = ['href' => self::absolute($href, $pageUrl), 'text' => $text];
            }
        }

        // visible text: addresses and numbers written out
        foreach ($xpath->query('//script|//style|//noscript') ?: [] as $node) {
            $node->parentNode?->removeChild($node);
        }
        $text = preg_replace('/\s+/', ' ', html_entity_decode($dom->textContent ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $plain = preg_replace(['/\s*[\[\(\{]\s*at\s*[\]\)\}]\s*/i', '/\s*[\[\(\{]\s*dot\s*[\]\)\}]\s*/i'], ['@', '.'], $text); // name [at] site [dot] com
        if (preg_match_all(self::EMAIL, $plain, $found)) {
            foreach ($found[0] as $candidate) {
                if ($email = self::cleanEmail($candidate)) {
                    $emails[$email] ??= null;
                }
            }
        }
        // a number only counts here when a word like phone, tel or call stands right before it
        if (preg_match_all('/(?:phone|tel(?:ephone)?|call(?: us)?|mobile|mob|ph|fax)\b[\s:.\-]*((?:\+|\()?\d[\d\s().\-]{6,18}\d)/i', $text, $found)) {
            foreach ($found[1] as $candidate) {
                if (stripos($candidate, 'fax') === false && ($phone = self::cleanPhone($candidate))) {
                    $phones[$phone] = true;
                }
            }
        }

        $names = array_filter($emails);

        return [
            'people' => array_slice($people, 0, 50),
            'emails' => array_slice(array_keys($emails), 0, 50),
            'phones' => array_slice(array_keys($phones), 0, 20),
            'names' => $names,
            'links' => array_slice($links, 0, 400),
        ];
    }

    /** Person data in a page's JSON-LD (it may be nested, or a list). */
    protected static function fromJsonLd(mixed $data, array &$people, array &$emails, array &$phones): void
    {
        if (! is_array($data)) {
            return;
        }
        foreach ($data as $value) {
            if (is_array($value)) {
                self::fromJsonLd($value, $people, $emails, $phones);
            }
        }
        $type = $data['@type'] ?? null;
        $types = array_map('strtolower', (array) (is_array($type) ? $type : [$type]));
        $email = isset($data['email']) && is_string($data['email']) ? self::cleanEmail(preg_replace('/^mailto:/i', '', $data['email'])) : null;
        $phone = isset($data['telephone']) && is_string($data['telephone']) ? self::cleanPhone($data['telephone']) : null;

        if (in_array('person', $types, true)) {
            $name = isset($data['name']) && is_string($data['name']) ? self::asName($data['name']) : null;
            if ($name || $email || $phone) {
                $people[] = ['name' => $name, 'email' => $email, 'phone' => $phone];
            }
        } elseif ($email || $phone) { // an organisation's or a contact point's details, without a person's name
            $email && ($emails[$email] ??= null);
            $phone && ($phones[$phone] = true);
        }
    }

    /** A usable, lower-case address, or null. */
    public static function cleanEmail(string $email): ?string
    {
        $email = strtolower(trim($email, " \t\n\r\0\x0B.,;:<>()[]\"'"));

        return filter_var($email, FILTER_VALIDATE_EMAIL) && ! preg_match(self::NOT_EMAILS, $email) ? $email : null;
    }

    /** A phone number worth keeping: 7 to 15 digits, not a date or an address. */
    public static function cleanPhone(string $phone): ?string
    {
        $phone = trim(preg_replace('/\s+/', ' ', $phone), " \t\n\r.,;:-");
        if (! ScrapeIntake::validPhone($phone) || preg_match('/^\d{4}[-.\/]\d{2}[-.\/]\d{2}$/', $phone) || preg_match('/^\d{1,3}(\.\d{1,3}){3}$/', $phone)) {
            return null;
        }

        return $phone;
    }

    /** Text that reads like a person's name (two to four capitalised words, no digits, not an address), or null. */
    public static function asName(string $text): ?string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text));
        if ($text === '' || str_contains($text, '@') || preg_match('/\d/', $text) || mb_strlen($text) > 60) {
            return null;
        }
        $words = explode(' ', $text);
        if (count($words) < 2 || count($words) > 4) {
            return null;
        }
        foreach ($words as $word) {
            if (! preg_match('/^\p{Lu}[\p{L}\'\-.]*$/u', $word)) {
                return null;
            }
        }

        return $text;
    }

    /** A link made absolute against the page it was found on. */
    public static function absolute(string $href, string $base): string
    {
        if (preg_match('~^https?://~i', $href)) {
            return strtok($href, '#') ?: $href;
        }
        $b = parse_url($base) ?: [];
        $origin = ($b['scheme'] ?? 'https').'://'.($b['host'] ?? '').(isset($b['port']) ? ':'.$b['port'] : '');
        if (str_starts_with($href, '//')) {
            return strtok(($b['scheme'] ?? 'https').':'.$href, '#') ?: '';
        }
        if (str_starts_with($href, '/')) {
            return strtok($origin.$href, '#') ?: '';
        }
        $dir = rtrim(substr($b['path'] ?? '/', 0, strrpos($b['path'] ?? '/', '/') + 1), '/');

        return strtok($origin.$dir.'/'.$href, '#') ?: '';
    }
}
