<?php

declare(strict_types=1);

namespace App\Services\InternalAi\Enrichment;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Reads WORDS (labels, aliases, translations) from public knowledge APIs, nothing else: no product, price,
 * specification or instruction ever comes from here. Every call has a short timeout, a shared per-minute
 * limit and a cache (misses and failures too), and any failure becomes a `null` result, never an exception,
 * so an outage of a source only means "nothing new learned today".
 *
 * Candidate shape: ['term', 'language' (en|bn), 'match' (label|alias|translation|redirect), 'source', 'source_ref',
 * 'license', 'description', 'entities' (how many different things the search found)].
 */
final class ExternalVocabularySources
{
    /**
     * @return array{candidates: list<array<string, mixed>>, ok: bool, limited: bool}
     */
    public function lookup(string $query): array
    {
        // The last gate before any network call: switching the feature off stops even jobs that were queued earlier.
        if (! config('internal_ai_enrichment.enabled')) {
            return ['candidates' => [], 'ok' => false, 'limited' => false];
        }

        $query = trim(preg_replace('/\s+/u', ' ', $query) ?? $query);
        $all = [];
        $ok = false;
        $limited = false;

        foreach (['wikidata' => fn () => $this->wikidata($query), 'mediawiki' => fn () => $this->mediawiki($query)] as $name => $fetch) {
            $key = 'internal-ai:enrich:'.$name.':'.sha1(mb_strtolower($query));
            $cached = Cache::get($key);

            if (is_array($cached)) {
                $ok = true;
                array_push($all, ...$cached);

                continue;
            }

            if (! RateLimiter::attempt('internal-ai-enrichment-http', (int) config('internal_ai_enrichment.requests_per_minute', 30), fn () => true, 60)) {
                $limited = true;

                continue;
            }

            $found = $fetch();

            if ($found === null) {
                continue;
            }

            $ok = true;
            Cache::put($key, $found, now()->addDays((int) config('internal_ai_enrichment.cache_days', 7)));
            array_push($all, ...$found);
        }

        return ['candidates' => $all, 'ok' => $ok, 'limited' => $limited];
    }

    /** @return list<array<string, mixed>>|null null when the source could not be read. */
    private function wikidata(string $query): ?array
    {
        $base = (string) config('internal_ai_enrichment.sources.wikidata.url');
        $search = $this->get($base, ['action' => 'wbsearchentities', 'search' => $query, 'language' => 'en', 'uselang' => 'en', 'type' => 'item', 'limit' => 5, 'format' => 'json']);

        if ($search === null) {
            return null;
        }

        $hits = array_values(array_filter((array) ($search['search'] ?? []), 'is_array'));

        if ($hits === []) {
            return [];
        }

        // Only the best match is read for words; how many different things matched is kept as an ambiguity signal.
        $top = $hits[0];
        $id = (string) ($top['id'] ?? '');

        if (preg_match('/^Q\d{1,12}$/', $id) !== 1) {
            return [];
        }

        $detail = $this->get($base, ['action' => 'wbgetentities', 'ids' => $id, 'props' => 'labels|aliases|descriptions', 'languages' => 'en|bn', 'format' => 'json']);

        if ($detail === null) {
            return null;
        }

        $entity = (array) ($detail['entities'][$id] ?? []);
        $description = $this->clean((string) ($entity['descriptions']['en']['value'] ?? $top['description'] ?? ''), 160);
        $distinct = count(array_unique(array_map(fn (array $hit): string => mb_strtolower((string) ($hit['description'] ?? '')), $hits)));
        $out = [];

        $push = function (string $term, string $language, string $match) use (&$out, $id, $description, $distinct): void {
            $term = $this->clean($term, 60);

            if ($term !== '') {
                $out[] = ['term' => $term, 'language' => $language, 'match' => $match, 'source' => 'wikidata', 'source_ref' => 'https://www.wikidata.org/wiki/'.$id,
                    'license' => (string) config('internal_ai_enrichment.sources.wikidata.license'), 'description' => $description, 'entities' => $distinct,
                    'top_label' => '', 'top_matches_query' => true];
            }
        };

        $label = $this->clean((string) ($entity['labels']['en']['value'] ?? $top['label'] ?? ''), 60);

        $push($label, 'en', 'label');

        foreach ((array) ($entity['aliases']['en'] ?? []) as $alias) {
            $push((string) ($alias['value'] ?? ''), 'en', 'alias');
        }

        $push((string) ($entity['labels']['bn']['value'] ?? ''), 'bn', 'translation');

        foreach ((array) ($entity['aliases']['bn'] ?? []) as $alias) {
            $push((string) ($alias['value'] ?? ''), 'bn', 'translation');
        }

        // Whether the entity found really is what was asked: its own label or one of its aliases is the query.
        $names = array_map(fn (array $c): string => mb_strtolower($c['term']), array_filter($out, fn (array $c): bool => $c['language'] === 'en'));
        $matches = in_array(mb_strtolower($query), $names, true);

        return array_map(fn (array $c): array => [...$c, 'top_label' => $label, 'top_matches_query' => $matches], $out);
    }

    /** @return list<array<string, mixed>>|null */
    private function mediawiki(string $query): ?array
    {
        $data = $this->get((string) config('internal_ai_enrichment.sources.mediawiki.url'), [
            'action' => 'query', 'format' => 'json', 'formatversion' => 2, 'titles' => $query, 'redirects' => 1,
            'prop' => 'langlinks', 'lllang' => 'bn', 'lllimit' => 1, 'list' => 'backlinks', 'bltitle' => $query, 'blfilterredir' => 'redirects', 'bllimit' => 15,
        ]);

        if ($data === null) {
            return null;
        }

        $query_ = (array) ($data['query'] ?? []);
        $page = (array) (($query_['pages'][0] ?? []));

        if (($page['missing'] ?? false) === true || ! isset($page['title'])) {
            return [];
        }

        $title = $this->clean((string) $page['title'], 60);
        $ref = 'https://en.wikipedia.org/wiki/'.rawurlencode(str_replace(' ', '_', $title));
        $license = (string) config('internal_ai_enrichment.sources.mediawiki.license');
        $out = [];

        foreach ((array) ($page['langlinks'] ?? []) as $link) {
            $term = $this->clean((string) ($link['title'] ?? ''), 60);

            if ($term !== '' && ($link['lang'] ?? 'bn') === 'bn') {
                $out[] = ['term' => $term, 'language' => 'bn', 'match' => 'translation', 'source' => 'mediawiki', 'source_ref' => $ref, 'license' => $license, 'description' => '', 'entities' => 1, 'top_label' => $title, 'top_matches_query' => true];
            }
        }

        foreach ((array) ($query_['backlinks'] ?? []) as $redirect) {
            $term = $this->clean((string) ($redirect['title'] ?? ''), 60);

            if ($term !== '' && ! str_contains($term, ':')) {
                $out[] = ['term' => $term, 'language' => 'en', 'match' => 'redirect', 'source' => 'mediawiki', 'source_ref' => $ref, 'license' => $license, 'description' => '', 'entities' => 1, 'top_label' => $title, 'top_matches_query' => true];
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    private function get(string $url, array $query): ?array
    {
        try {
            $response = Http::withUserAgent((string) config('internal_ai_enrichment.user_agent'))
                ->timeout((int) config('internal_ai_enrichment.timeout_seconds', 6))
                ->connectTimeout(3)
                ->acceptJson()
                ->get($url, $query);

            if (! $response->successful() || ! is_array($json = $response->json()) || isset($json['error'])) {
                return null;
            }

            return $json;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Plain text only: tags, control and invisible characters removed, length capped. Never executed or rendered as HTML. */
    private function clean(string $text, int $limit): string
    {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[\p{C}\x{200B}-\x{200D}\x{FEFF}]+/u', ' ', $text) ?? '';

        return mb_substr(trim(preg_replace('/\s+/u', ' ', $text) ?? ''), 0, $limit);
    }
}
