<?php

namespace App\Services\Scrape;

/** What a website's robots.txt allows. A small, careful reader: the most specific rule wins, and Allow wins a tie. */
class Robots
{
    /** @param list<array{allow: bool, pattern: string}> $rules */
    public function __construct(protected array $rules = [], public readonly float $crawlDelay = 0.0)
    {
    }

    /** Everything is allowed (the site has no robots.txt). */
    public static function allowAll(): self
    {
        return new self();
    }

    /** Nothing is allowed (the site refuses access to robots.txt itself). */
    public static function denyAll(): self
    {
        return new self([['allow' => false, 'pattern' => '/']]);
    }

    /** The rules for our crawler: the group that names it, otherwise the group for everybody (*). */
    public static function parse(string $body, string $agent): self
    {
        $token = strtolower(explode('/', $agent)[0]);
        $groups = [];
        $current = null;
        $lastWasAgent = false;
        foreach (preg_split('/\r\n|\r|\n/', $body) ?: [] as $line) {
            $line = trim(preg_replace('/#.*$/', '', $line));
            if ($line === '' || ! str_contains($line, ':')) {
                continue;
            }
            [$field, $value] = array_map('trim', explode(':', $line, 2));
            $field = strtolower($field);
            if ($field === 'user-agent') {
                if (! $lastWasAgent) {
                    $current = count($groups);
                    $groups[$current] = ['agents' => [], 'rules' => [], 'delay' => 0.0];
                }
                $groups[$current]['agents'][] = strtolower($value);
                $lastWasAgent = true;

                continue;
            }
            $lastWasAgent = false;
            if ($current === null) {
                continue;
            }
            if ($field === 'allow' || $field === 'disallow') {
                if ($value !== '') { // an empty Disallow allows everything
                    $groups[$current]['rules'][] = ['allow' => $field === 'allow', 'pattern' => $value];
                }
            } elseif ($field === 'crawl-delay' && is_numeric($value)) {
                $groups[$current]['delay'] = (float) $value;
            }
        }

        $named = array_filter($groups, fn ($g) => collect($g['agents'])->contains(fn ($a) => $a !== '*' && $a !== '' && str_contains($token, $a)));
        $everyone = array_filter($groups, fn ($g) => in_array('*', $g['agents'], true));
        $chosen = $named ?: $everyone;

        return new self(array_merge(...array_column($chosen, 'rules') ?: [[]]), (float) max(array_column($chosen, 'delay') ?: [0]));
    }

    /** May this path (with its query string) be read? */
    public function allows(string $pathAndQuery): bool
    {
        $best = null;
        foreach ($this->rules as $rule) {
            if (! preg_match($this->regex($rule['pattern']), $pathAndQuery)) {
                continue;
            }
            $length = strlen($rule['pattern']);
            if ($best === null || $length > $best['length'] || ($length === $best['length'] && $rule['allow'])) {
                $best = ['length' => $length, 'allow' => $rule['allow']];
            }
        }

        return $best === null || $best['allow'];
    }

    /** A robots.txt pattern: a prefix, where * matches anything and a final $ means "ends here". */
    protected function regex(string $pattern): string
    {
        $end = str_ends_with($pattern, '$');
        $body = preg_quote($end ? substr($pattern, 0, -1) : $pattern, '~');

        return '~^'.str_replace('\*', '.*', $body).($end ? '$' : '').'~';
    }
}
