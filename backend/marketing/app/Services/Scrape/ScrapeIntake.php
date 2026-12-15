<?php

namespace App\Services\Scrape;

use App\Enums\ScrapeRequire;
use App\Enums\ScrapeStatus;
use App\Models\Company;
use App\Models\PeopleList;
use App\Models\Person;
use App\Models\ScrapeLog;
use App\Models\Tag;
use App\Services\Automation;
use App\Services\PersonSources;
use Illuminate\Support\Str;
use Throwable;

/**
 * Takes the people a scraper (an outside one, or the app's own crawler) found and puts them in People, one at a time, writing a line in
 * the scrape log for each. A new person is added NOT subscribed. Someone who is already known is only completed, never overwritten and
 * never re-subscribed. It works for a company without anyone being signed in, so a background crawl can use it.
 */
class ScrapeIntake
{
    /**
     * @param  array<array-key, array<string, mixed>>  $rows  each: email, phone, first_name, last_name, source_url
     * @param  string|null  $domain  the website they were found on (the crawler), for the log
     * @return list<array{index: int, status: string, message: string|null, person_id: int|null}>
     */
    public static function ingest(Company $company, array $rows, string $scraper, ?string $domain = null): array
    {
        $settings = ScrapeSettings::get($company);
        $tags = Tag::withoutGlobalScope('company')->where('company_id', $company->id)->whereIn('id', $settings['tag_ids'])->pluck('id')->all();
        $lists = PeopleList::withoutGlobalScope('company')->where('company_id', $company->id)->whereIn('id', $settings['list_ids'])->pluck('id')->all();

        $results = [];
        foreach (array_values($rows) as $i => $row) {
            $row = self::clean($row);
            try {
                [$status, $message, $person] = self::one($company, $row, $settings, $tags, $lists, $scraper);
            } catch (Throwable $e) {
                report($e);
                [$status, $message, $person] = [ScrapeStatus::Failed, 'It could not be saved.', null];
            }
            self::log($company, $status, [
                'person_id' => $person?->id, 'email' => $row['email'], 'phone' => $row['phone'],
                'name' => trim(($row['first_name'] ?? '').' '.($row['last_name'] ?? '')) ?: null,
                'source_url' => $row['source_url'], 'scraper' => $scraper, 'message' => $message, 'domain' => $domain,
            ]);
            $results[] = ['index' => $i, 'status' => $status->value, 'message' => $message, 'person_id' => $person?->id];
        }

        return $results;
    }

    /** One line in the scraping log (a person that arrived, a page that was read, a request that was turned away). */
    public static function log(Company $company, ScrapeStatus $status, array $values): ScrapeLog
    {
        $log = (new ScrapeLog())->forceFill([
            'company_id' => $company->id, 'status' => $status,
            'person_id' => $values['person_id'] ?? null, 'email' => $values['email'] ?? null, 'phone' => $values['phone'] ?? null,
            'name' => isset($values['name']) ? mb_substr($values['name'], 0, 255) : null,
            'source_url' => isset($values['source_url']) ? mb_substr($values['source_url'], 0, 500) : null,
            'scraper' => isset($values['scraper']) ? mb_substr($values['scraper'], 0, 80) : null,
            'domain' => isset($values['domain']) ? mb_substr($values['domain'], 0, 190) : null,
            'message' => isset($values['message']) ? mb_substr($values['message'], 0, 500) : null,
        ]);
        $log->save();

        return $log;
    }

    /** The row in a tidy, safe shape: trimmed, an email in lower case, an address only if it is a web address. */
    protected static function clean(array $row): array
    {
        $text = fn ($key, $max) => ($v = trim((string) ($row[$key] ?? ''))) === '' ? null : mb_substr($v, 0, $max);
        $url = $text('source_url', 500);

        return [
            'email' => ($e = $text('email', 255)) ? Str::lower($e) : null,
            'phone' => $text('phone', 30),
            'first_name' => $text('first_name', 100),
            'last_name' => $text('last_name', 100),
            'source_url' => $url && preg_match('~^https?://~i', $url) ? $url : null,
        ];
    }

    /** A phone number has 7 to 15 digits (E.164), whatever spaces, dashes, brackets or a leading + it is written with. */
    public static function validPhone(string $phone): bool
    {
        $digits = preg_replace('/\D+/', '', $phone);

        return preg_match('/^[\d\s()+\-.]+$/', $phone) === 1 && strlen($digits) >= 7 && strlen($digits) <= 15;
    }

    /** @return array{0: ScrapeStatus, 1: string|null, 2: Person|null} */
    protected static function one(Company $company, array $row, array $settings, array $tagIds, array $listIds, string $scraper): array
    {
        $need = ScrapeRequire::tryFrom((string) $settings['accept']) ?? ScrapeRequire::Email;

        // what comes but is not usable: a reason when it was required, otherwise it is simply left out
        if ($row['email'] !== null && ! filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
            if ($need->needsEmail()) {
                return [ScrapeStatus::Skipped, 'That is not a valid email address.', null];
            }
            $row['email'] = null;
        }
        if ($row['phone'] !== null && ! self::validPhone($row['phone'])) {
            if ($need->needsPhone()) {
                return [ScrapeStatus::Skipped, 'That is not a valid phone number.', null];
            }
            $row['phone'] = null;
        }
        if ($need->needsEmail() && $row['email'] === null) {
            return [ScrapeStatus::Skipped, 'It has no email address.', null];
        }
        if ($need->needsPhone() && $row['phone'] === null) {
            return [ScrapeStatus::Skipped, 'It has no phone number.', null];
        }
        if ($need === ScrapeRequire::Either && $row['email'] === null && $row['phone'] === null) {
            return [ScrapeStatus::Skipped, 'It has no email address or phone number.', null];
        }
        if ($row['email'] !== null) {
            $domain = Str::after($row['email'], '@');
            if (ScrapeSettings::listed($domain, $settings['blocked_domains'])) {
                return [ScrapeStatus::Skipped, "The email domain $domain is blocked in Scrap settings.", null];
            }
        }
        // with a list of allowed domains, only people on those domains are added
        if ($settings['allowed_domains'] && ($row['email'] === null || ! ScrapeSettings::listed(Str::after($row['email'], '@'), $settings['allowed_domains']))) {
            return [ScrapeStatus::Skipped, $row['email'] === null ? 'It has no email address, so it cannot be on an allowed domain.' : 'The email domain '.Str::after($row['email'], '@').' is not one of the allowed domains in Scrap settings.', null];
        }

        $people = fn () => Person::withoutGlobalScope('company')->where('company_id', $company->id);
        // by email when there is one; otherwise by phone. A person known only by phone is also found when they now come with an email.
        $person = $row['email'] !== null ? $people()->where('email', $row['email'])->first() : null;
        if (! $person && $row['phone'] !== null) {
            $person = $people()->where('phone', $row['phone'])->when($row['email'] !== null, fn ($q) => $q->whereNull('email'))->first();
        }
        $created = $person === null;
        $changed = false;
        $fields = array_filter(['first_name' => $row['first_name'], 'last_name' => $row['last_name'], 'phone' => $row['phone']], fn ($v) => $v !== null);

        if ($created) {
            $person = (new Person())->forceFill($fields + ['company_id' => $company->id, 'email' => $row['email'], 'source' => 'scrape', 'is_subscribed' => false]);
            $person->save();
        } elseif ($settings['update_existing']) {
            foreach ($fields as $field => $value) {
                if (blank($person->{$field})) { // completed, never overwritten
                    $person->{$field} = $value;
                }
            }
            if (blank($person->email) && $row['email'] !== null) {
                $person->email = $row['email'];
            }
            $changed = $person->isDirty();
            $person->save();
        }

        $newTags = array_values(array_diff($tagIds, $person->tags()->pluck('tags.id')->all()));
        $newLists = array_values(array_diff($listIds, $person->lists()->pluck('people_lists.id')->all()));
        $person->tags()->syncWithoutDetaching($tagIds);
        $person->lists()->syncWithoutDetaching($listIds);

        PersonSources::seen($person, 'scrape', ['created' => $created, 'changed' => $changed, 'external_id' => $row['source_url'] ?? '', 'label' => $scraper]);
        if ($settings['run_workflows']) {
            Automation::personChanged($person, $created, $newLists, $newTags); // off by default: a big scrape must not email everyone by surprise
        }

        if ($created) {
            return [ScrapeStatus::Added, null, $person];
        }
        if ($changed || $newTags || $newLists) {
            return [ScrapeStatus::Updated, 'Already in People: '.($changed ? 'completed' : 'tagged / added to the list').'.', $person];
        }

        return [ScrapeStatus::Skipped, 'Already in People, nothing new.', $person];
    }
}
