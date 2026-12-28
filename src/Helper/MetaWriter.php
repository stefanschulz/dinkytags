<?php

/**
 * @package     TheLoom.Plugin
 * @subpackage  System.DinkyTags
 *
 * @copyright   Copyright (C) 2026 The Loom / Stefan Schulz. All rights reserved.
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * @link        https://www.the-loom.de
 */

namespace TheLoom\Plugin\System\DinkyTags\Helper;

use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Document\HtmlDocument;
use Joomla\CMS\Uri\Uri;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Writes the resolved payload to the document as Open Graph + Twitter Card meta.
 *
 * All values are built into one map and written once per key. Plain strings are
 * passed to setMetaData(); Joomla escapes them on render, so the whole URL is never
 * urlencode()d here.
 *
 * @since  1.0.0
 */
final class MetaWriter
{
    /**
     * Minimum resolved image width (px) for twitter:card = summary_large_image.
     *
     * @since  1.0.0
     */
    private const LARGE_IMAGE_MIN_WIDTH = 300;

    /**
     * Default strip_query_params value, mirroring the manifest.
     *
     * @since  1.0.0
     */
    private const DEFAULT_STRIP = 'utm_source,utm_medium,utm_campaign,utm_term,utm_content,fbclid,gclid,mc_cid,mc_eid';

    /**
     * og:* keys that override_mode=only-if-missing must not overwrite when another
     * extension has already set them (via setMetaData() or a raw custom <meta>).
     *
     * The spec names og:title / og:description / og:image; the type, URL, site name
     * and locale are guarded the same way so a component that already describes the
     * page is left fully intact.
     *
     * @since  1.0.0
     */
    private const GUARDED = [
        'og:type',
        'og:title',
        'og:description',
        'og:url',
        'og:image',
        'og:site_name',
        'og:locale',
    ];

    /**
     * og:image side-channel keys that only make sense next to our own og:image.
     *
     * @since  1.0.0
     */
    private const IMAGE_DEPENDENTS = ['og:image:width', 'og:image:height', 'og:image:alt'];

    /**
     * Scripts, styles and comments may quote a tag without containing one.
     */
    private const QUOTING_BLOCK = '#(<script\b.*?</script>|<style\b.*?</style>|<!--.*?-->)#is';

    /**
     * A <meta> tag; ">" inside a quoted attribute value does not end it.
     *
     * @since  1.2.0
     */
    private const META_TAG = '/<meta\b(?:[^>"\']++|"[^"]*"|\'[^\']*\')*+>/i';

    /**
     * Guards the repeated article:tag output against a double run within one request.
     *
     * @var    boolean
     * @since  1.0.0
     */
    private static bool $tagsWritten = false;

    /**
     * Human-readable log of every decision, for the debug comment.
     *
     * @var    string[]
     * @since  1.0.0
     */
    private array $decisions = [];

    /**
     * @param   HtmlDocument     $doc     The current document.
     * @param   SiteApplication  $app     The site application.
     * @param   Registry         $params  The plugin parameters.
     *
     * @since   1.0.0
     */
    public function __construct(
        private readonly HtmlDocument $doc,
        private readonly SiteApplication $app,
        private readonly Registry $params
    ) {
    }

    /**
     * Writes all tags for the given payload and returns the decision log.
     *
     * @param   array{type:string, title:string, description:string, image:array|null, article:array|null}  $data
     *
     * @return  string[]
     *
     * @since   1.0.0
     */
    public function write(array $data): array
    {
        $effective = $this->applyProperties($this->collectOpenGraph($data));
        $this->writeArticleMeta($data, $effective['og:type'] ?? '');
        $this->writeTwitter($data, $effective);

        return $this->decisions;
    }

    /**
     * Builds the ordered og:* map, dropping empty values.
     *
     * @param   array  $data  The payload.
     *
     * @return  array<string, string>
     *
     * @since   1.0.0
     */
    private function collectOpenGraph(array $data): array
    {
        $og = [
            'og:type'        => (string) ($data['type'] ?? 'website'),
            'og:title'       => trim((string) ($data['title'] ?? '')),
            'og:description' => trim((string) ($data['description'] ?? '')),
            'og:url'         => $this->resolveUrl(),
            'og:site_name'   => trim((string) $this->app->get('sitename', '')),
            'og:locale'      => $this->resolveLocale(),
        ];

        $image = $data['image'] ?? null;

        if (\is_array($image) && !empty($image['url'])) {
            $og['og:image'] = (string) $image['url'];

            if (!empty($image['width'])) {
                $og['og:image:width'] = (string) (int) $image['width'];
            }

            if (!empty($image['height'])) {
                $og['og:image:height'] = (string) (int) $image['height'];
            }

            $alt = trim((string) ($image['alt'] ?? ''));

            if ($alt !== '') {
                $og['og:image:alt'] = $alt;
            }
        }

        return array_filter($og, static fn ($value): bool => $value !== '');
    }

    /**
     * Writes the og:* map, honouring override_mode, and returns the values that are
     * in force on the page afterwards: ours, and whatever else is there.
     *
     * @param   array<string, string>  $og  The og:* map.
     *
     * @return  array<string, string>
     *
     * @since   1.0.0
     */
    private function applyProperties(array $og): array
    {
        $always         = (string) $this->params->get('override_mode', 'only-if-missing') === 'always';
        $keepOtherImage = false;

        if ($always) {
            $this->removeForeignOpenGraph(array_keys($og));
        }

        $custom = $this->customOpenGraph();

        $metaTags = $this->doc->getHeadData()['metaTags'] ?? [];
        $inMeta   = self::existingOpenGraph($metaTags, []);

        // Also counts for keys we have no value for: the Twitter block has to
        // describe the image that is really on the page.
        $effective = self::existingOpenGraph($metaTags, $custom);

        foreach ($og as $key => $value) {
            if (!$always) {
                // only-if-missing guards the GUARDED keys against a value set
                // earlier via setMetaData().
                $existing = \in_array($key, self::GUARDED, true) ? ($inMeta[$key] ?? '') : '';

                // Also keep *any* og:* another extension already emitted as a raw
                // custom <meta> tag (a component view using addCustomTag, e.g.
                // iCagenda) - getMetaData() cannot see those.
                if ($existing === '' && isset($custom[$key])) {
                    $existing = trim($custom[$key]);
                }

                if ($existing !== '') {
                    $effective[$key]  = $existing;
                    $keepOtherImage   = $keepOtherImage || $key === 'og:image';
                    $this->decisions[] = 'keep ' . $key . ' (set elsewhere)';

                    continue;
                }
            }

            if ($keepOtherImage && \in_array($key, self::IMAGE_DEPENDENTS, true)) {
                $this->decisions[] = 'skip ' . $key . ' (og:image kept from elsewhere)';

                continue;
            }

            // Width or alt found for an image we are about to replace do not apply.
            if ($key === 'og:image') {
                $effective = array_diff_key($effective, array_flip(self::IMAGE_DEPENDENTS));
            }

            $this->doc->setMetaData($key, $value, 'property');
            $effective[$key]  = $value;
            $this->decisions[] = 'set ' . $key;
        }

        return $effective;
    }

    /**
     * Every og:* value on the page. A meta tag wins over a raw custom <meta>, and of
     * the meta tags "property" wins over "name" (what setMetaData() uses by default).
     *
     * @param   array                  $metaTags  The 'metaTags' entry of the head data.
     * @param   array<string, string>  $custom    og:* present as raw custom tags.
     *
     * @return  array<string, string>  Empty values are left out.
     *
     * @since   1.2.0
     */
    public static function existingOpenGraph(array $metaTags, array $custom): array
    {
        $found = array_map('trim', $custom);

        foreach (['name', 'property'] as $attribute) {
            foreach ($metaTags[$attribute] ?? [] as $key => $content) {
                $content = trim((string) $content);

                if ($content !== '' && str_starts_with((string) $key, 'og:')) {
                    $found[$key] = $content;
                }
            }
        }

        return array_filter($found, 'strlen');
    }

    /**
     * The card type: the large one needs an image that is wide enough, or of
     * unknown size.
     *
     * @param   string        $image  The image URL in force, '' for none.
     * @param   integer|null  $width  Its width, null when unknown.
     *
     * @return  string  'summary_large_image' or 'summary'.
     *
     * @since   1.2.0
     */
    public static function twitterCard(string $image, ?int $width): string
    {
        if ($image === '') {
            return 'summary';
        }

        return $width === null || $width >= self::LARGE_IMAGE_MIN_WIDTH ? 'summary_large_image' : 'summary';
    }

    /**
     * Takes another extension's tags off the page for the keys about to be written:
     * setMetaData() alone cannot replace a raw <meta> added with addCustomTag().
     *
     * @param   string[]  $keys  The og:* keys about to be written.
     *
     * @return  void
     *
     * @since   1.2.0
     */
    private function removeForeignOpenGraph(array $keys): void
    {
        $head     = $this->doc->getHeadData();
        $metaTags = $head['metaTags'] ?? [];
        $custom   = $head['custom'] ?? [];
        $cleaned  = self::removeCustomOpenGraph($custom, $keys);

        foreach (['name', 'property'] as $attribute) {
            foreach (array_keys($metaTags[$attribute] ?? []) as $key) {
                if (self::isReplaced(strtolower((string) $key), $keys)) {
                    unset($metaTags[$attribute][$key]);
                }
            }
        }

        if ($cleaned !== $custom) {
            $this->decisions[] = 'remove replaced custom tags';
        }

        $this->doc->setHeadData(['metaTags' => $metaTags, 'custom' => $cleaned]);
    }

    /**
     * Removes the <meta> tags of the given og:* keys from raw custom head chunks and
     * keeps everything else. Replacing og:image also removes its og:image:* details.
     *
     * @param   array     $chunks  The 'custom' entries of the head data.
     * @param   string[]  $keys    The og:* keys being replaced.
     *
     * @return  array  The remaining chunks; a chunk left empty is dropped.
     *
     * @since   1.2.0
     */
    public static function removeCustomOpenGraph(array $chunks, array $keys): array
    {
        $cleaned = [];

        foreach ($chunks as $index => $chunk) {
            $parts = preg_split(self::QUOTING_BLOCK, (string) $chunk, -1, PREG_SPLIT_DELIM_CAPTURE);

            for ($i = 0, $count = \count($parts); $i < $count; $i += 2) {
                $parts[$i] = preg_replace_callback(
                    self::META_TAG,
                    static fn (array $m): string => self::isReplaced(self::openGraphKey($m[0]), $keys) ? '' : $m[0],
                    $parts[$i]
                );
            }

            $result = implode('', $parts);

            if ($result !== $chunk) {
                $result = trim($result);
            }

            if ($result !== '') {
                $cleaned[$index] = $result;
            }
        }

        return $cleaned;
    }

    /**
     * Whether writing the given keys replaces a tag published under $key.
     *
     * @param   string|null  $key   The key of an existing tag, null when it is not Open Graph.
     * @param   string[]     $keys  The og:* keys being written.
     *
     * @return  boolean
     *
     * @since   1.2.0
     */
    private static function isReplaced(?string $key, array $keys): bool
    {
        if ($key === null) {
            return false;
        }

        return \in_array($key, $keys, true)
            || (str_starts_with($key, 'og:image:') && \in_array('og:image', $keys, true));
    }

    /**
     * The og:* key a single <meta> tag declares.
     *
     * @param   string  $tag  The tag.
     *
     * @return  string|null  Lower-cased key, or null.
     *
     * @since   1.2.0
     */
    private static function openGraphKey(string $tag): ?string
    {
        // \s, not \b: "data-name" is not "name".
        return preg_match('/\s(?:property|name)\s*=\s*(["\'])\s*(og:[a-z0-9_:.\-]+)\s*\1/i', $tag, $m)
            ? strtolower($m[2])
            : null;
    }

    /**
     * Collects og:* values already on the document as raw custom <meta> tags
     * (added via Document::addCustomTag, typically by a component view - e.g.
     * iCagenda's event view).
     *
     * Tolerant of attribute order, single/double quotes and whitespace around
     * "=", since the markup is authored by other extensions.
     *
     * @return  array<string, string>  Lower-cased og key => decoded content.
     *
     * @since   1.0.0
     */
    private function customOpenGraph(): array
    {
        return self::parseCustomOpenGraph($this->doc->getHeadData()['custom'] ?? []);
    }

    /**
     * Extracts the og:* properties from raw custom head chunks, whether a tag uses
     * "property" or "name".
     *
     * The property name allows underscores and digits (og:site_name,
     * og:image:secure_url, og:locale:alternate).
     *
     * @param   array  $chunks  The 'custom' entries of the head data.
     *
     * @return  array<string, string>  Lower-cased og key => decoded content.
     *
     * @since   1.1.1
     */
    public static function parseCustomOpenGraph(array $chunks): array
    {
        $found = [];

        foreach ($chunks as $chunk) {
            if (!\is_string($chunk) || stripos($chunk, 'og:') === false) {
                continue;
            }

            $markup = implode(' ', preg_split(self::QUOTING_BLOCK, $chunk));

            if (!preg_match_all(self::META_TAG, $markup, $tags)) {
                continue;
            }

            foreach ($tags[0] as $tag) {
                $key = self::openGraphKey($tag);

                if ($key !== null && preg_match('/\bcontent\s*=\s*(["\'])(.*?)\1/is', $tag, $c)) {
                    $found[$key] = html_entity_decode($c[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
            }
        }

        return $found;
    }

    /**
     * Writes fb:app_id (if set) and, for articles, the article:* block.
     *
     * @param   array   $data  The payload.
     * @param   string  $type  The og:type in force, which may be another extension's.
     *
     * @return  void
     *
     * @since   1.0.0
     */
    private function writeArticleMeta(array $data, string $type): void
    {
        $fbAppId = trim((string) $this->params->get('fb_app_id', ''));

        if ($fbAppId !== '') {
            $this->doc->setMetaData('fb:app_id', $fbAppId, 'property');
            $this->decisions[] = 'set fb:app_id';
        }

        if ($type !== 'article' || empty($data['article'])) {
            return;
        }

        $meta = $data['article'];

        $map = [
            'article:published_time' => $meta['published'] ?? null,
            'article:modified_time'  => $meta['modified'] ?? null,
            'article:section'        => $meta['section'] ?? null,
            'article:author'         => $meta['author'] ?? null,
        ];

        foreach ($map as $key => $value) {
            $value = trim((string) $value);

            if ($value !== '') {
                $this->doc->setMetaData($key, $value, 'property');
                $this->decisions[] = 'set ' . $key;
            }
        }

        $tags = array_values(
            array_unique(array_filter(array_map('trim', (array) ($meta['tags'] ?? [])), 'strlen'))
        );

        if ($tags !== [] && !self::$tagsWritten) {
            foreach ($tags as $tag) {
                $this->doc->addCustomTag(
                    '<meta property="article:tag" content="' . htmlspecialchars($tag, ENT_QUOTES, 'UTF-8') . '">'
                );
            }

            self::$tagsWritten = true;
            $this->decisions[] = \sprintf('add %d article:tag', \count($tags));
        }
    }

    /**
     * Writes the twitter:* block when emit_twitter is on.
     *
     * @param   array                  $data       The payload.
     * @param   array<string, string>  $effective  The og:* values in force.
     *
     * @return  void
     *
     * @since   1.0.0
     */
    private function writeTwitter(array $data, array $effective): void
    {
        if ((int) $this->params->get('emit_twitter', 1) !== 1) {
            return;
        }

        $ownImageUrl = \is_array($data['image'] ?? null) ? ($data['image']['url'] ?? null) : null;
        $effImage    = $effective['og:image'] ?? '';

        // The width published next to the image; else ours, if it is our image.
        $width = (int) ($effective['og:image:width'] ?? 0) ?: null;

        if ($width === null && $effImage !== '' && $effImage === $ownImageUrl) {
            $width = $data['image']['width'] ?? null;
        }

        $twitter = [
            'twitter:card'        => self::twitterCard($effImage, $width),
            'twitter:title'       => $effective['og:title'] ?? trim((string) ($data['title'] ?? '')),
            'twitter:description' => $effective['og:description'] ?? trim((string) ($data['description'] ?? '')),
        ];

        if ($effImage !== '') {
            $twitter['twitter:image'] = $effImage;
            $alt = $effective['og:image:alt']
                ?? trim((string) (\is_array($data['image'] ?? null) ? ($data['image']['alt'] ?? '') : ''));

            if ($alt !== '') {
                $twitter['twitter:image:alt'] = $alt;
            }
        }

        $twitter['twitter:site']    = $this->handle('twitter_site');
        $twitter['twitter:creator'] = $this->handle('twitter_creator');

        foreach ($twitter as $key => $value) {
            if (trim((string) $value) === '') {
                continue;
            }

            $this->doc->setMetaData($key, $value, 'name');
            $this->decisions[] = 'set ' . $key;
        }
    }

    /**
     * Resolves og:url: reuse the page canonical if present, else build from the
     * current request, then drop the configured tracking query parameters.
     *
     * @return  string
     *
     * @since   1.0.0
     */
    private function resolveUrl(): string
    {
        $url = $this->canonicalFromHead();

        if ($url === '') {
            $url = Uri::getInstance()->toString(['scheme', 'host', 'port', 'path', 'query']);
            $this->decisions[] = 'og:url: built from request';
        } else {
            $this->decisions[] = 'og:url: reused page canonical';
        }

        return $this->stripQueryParams($url);
    }

    /**
     * Returns the URL of the first rel="canonical" link already on the document.
     *
     * @return  string
     *
     * @since   1.0.0
     */
    private function canonicalFromHead(): string
    {
        return self::canonicalFromLinks($this->doc->getHeadData()['links'] ?? []);
    }

    /**
     * Extracts the canonical URL from the head links, as a plain URL.
     *
     * Joomla's SEF plugin adds the link HTML-escaped when a domain is configured
     * there; setMetaData() escapes again on render, so the escaping is undone here.
     * htmlspecialchars_decode() on purpose: it leaves a plain URL with parameters
     * such as "&copy=1" alone.
     *
     * @param   array  $links  The 'links' entries of the head data, keyed by href.
     *
     * @return  string  The URL, or an empty string.
     *
     * @since   1.2.0
     */
    public static function canonicalFromLinks(array $links): string
    {
        foreach ($links as $href => $link) {
            $relation = \is_array($link) ? ($link['relation'] ?? '') : '';

            if (strtolower((string) $relation) === 'canonical' && \is_string($href) && $href !== '') {
                return htmlspecialchars_decode($href, ENT_QUOTES);
            }
        }

        return '';
    }

    /**
     * Removes the configured query keys from a URL, preserving the order and
     * encoding of the parameters that remain. Never touches the path.
     *
     * @param   string  $url  The URL.
     *
     * @return  string
     *
     * @since   1.0.0
     */
    private function stripQueryParams(string $url): string
    {
        if ((int) $this->params->get('strip_query_params_enable', 1) !== 1) {
            return $url;
        }

        $strip = $this->csvParam('strip_query_params', self::DEFAULT_STRIP);

        if ($strip === [] || !str_contains($url, '?')) {
            return $url;
        }

        $fragment = '';

        if (str_contains($url, '#')) {
            [$url, $frag] = explode('#', $url, 2);
            $fragment     = '#' . $frag;
        }

        [$base, $queryString] = explode('?', $url, 2);
        $keep = [];

        foreach (explode('&', $queryString) as $pair) {
            if ($pair === '') {
                continue;
            }

            $name = urldecode(explode('=', $pair, 2)[0]);

            if (!\in_array($name, $strip, true)) {
                $keep[] = $pair;
            }
        }

        if ($keep === []) {
            return $base . $fragment;
        }

        return $base . '?' . implode('&', $keep) . $fragment;
    }

    /**
     * Resolves og:locale from the og_locale param. 'auto' derives it from the active
     * site language tag as language_TERRITORY, e.g. de-DE -> de_DE, and a language
     * tag with a script subtag such as zh-Hans-CN -> zh_CN (og:locale has no place
     * for the script).
     *
     * @return  string
     *
     * @since   1.0.0
     */
    private function resolveLocale(): string
    {
        $override = trim((string) $this->params->get('og_locale', 'auto'));

        if ($override !== '' && strtolower($override) !== 'auto') {
            return $override;
        }

        $parts = array_values(array_filter(explode('-', $this->app->getLanguage()->getTag()), 'strlen'));

        if ($parts === []) {
            return '';
        }

        if (\count($parts) === 1) {
            return $parts[0];
        }

        // First segment is the language; the last is the territory.
        return $parts[0] . '_' . strtoupper($parts[\count($parts) - 1]);
    }

    /**
     * Normalises an @handle parameter, adding the leading @ when missing.
     *
     * @param   string  $param  The parameter name.
     *
     * @return  string  The handle, or an empty string.
     *
     * @since   1.0.0
     */
    private function handle(string $param): string
    {
        $handle = trim((string) $this->params->get($param, ''));

        if ($handle === '') {
            return '';
        }

        return str_starts_with($handle, '@') ? $handle : '@' . $handle;
    }

    /**
     * Reads a comma-separated parameter into a trimmed, non-empty list.
     *
     * The default applies only when the parameter has never been saved; a cleared
     * field means an empty list. Registry::get() returns the default for an empty
     * string too, so read the raw params array to tell the two apart.
     *
     * @param   string  $name     The parameter name.
     * @param   string  $default  The default raw value for a never-saved config.
     *
     * @return  string[]
     *
     * @since   1.0.0
     */
    private function csvParam(string $name, string $default): array
    {
        $params = $this->params->toArray();
        $raw    = \array_key_exists($name, $params) ? (string) $params[$name] : $default;

        return array_values(array_filter(array_map('trim', explode(',', $raw)), 'strlen'));
    }
}
