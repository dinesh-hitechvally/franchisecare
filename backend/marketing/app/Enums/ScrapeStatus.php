<?php

namespace App\Enums;

/** One line of the scraping log: what happened to a person the crawler found, or to a page it tried to read. */
enum ScrapeStatus: string
{
    // a person the crawler found
    case Added = 'ADDED';     // a new person was created
    case Updated = 'UPDATED'; // someone already in People was completed, or got the scrape tags / lists
    case Skipped = 'SKIPPED'; // nothing was done: already known and unchanged, not usable, or from a blocked domain
    case Failed = 'FAILED';   // something went wrong while saving it

    // a page the crawler tried to read
    case Fetched = 'FETCHED';         // the page was read
    case Blocked = 'BLOCKED';         // it was not read: the website's robots.txt does not allow it, or the website is on the blocked list
    case Unreachable = 'UNREACHABLE'; // it could not be read (no answer, an error, not a web page, not allowed)

    // looking for websites to search (only while no website is listed)
    case Searched = 'SEARCHED';       // a web search for some words was made
    case Discovered = 'DISCOVERED';   // a new website was found, through a web search or a link

    public function label(): string
    {
        return ucfirst(strtolower($this->value));
    }
}
