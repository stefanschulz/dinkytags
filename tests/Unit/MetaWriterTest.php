<?php

/**
 * @package     TheLoom.Plugin
 * @subpackage  System.DinkyTags
 *
 * @copyright   Copyright (C) 2026 The Loom / Stefan Schulz. All rights reserved.
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * @link        https://www.the-loom.de
 */

namespace TheLoom\Plugin\System\DinkyTags\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TheLoom\Plugin\System\DinkyTags\Helper\MetaWriter;

final class MetaWriterTest extends TestCase
{
    /**
     * Raw custom <meta> chunks as other extensions write them, and the og:* map
     * the only-if-missing guard has to see.
     *
     * @return  array<string, array{0: string[], 1: array<string, string>}>
     */
    public static function customChunks(): array
    {
        return [
            'commented out and quoted tags do not count' => [
                [
                    '<!-- <meta property="og:title" content="old"> -->',
                    '<script>var t = \'<meta property="og:image" content="x.png">\';</script>'
                        . '<meta property="og:type" content="event">',
                ],
                ['og:type' => 'event'],
            ],
            'plain keys'                      => [
                ['<meta property="og:title" content="T">'],
                ['og:title' => 'T'],
            ],
            // Regression: the pattern used to stop at the underscore, so a custom
            // og:site_name was never seen and DinkyTags emitted a second one.
            'underscore in the key'           => [
                ['<meta property="og:site_name" content="Site">'],
                ['og:site_name' => 'Site'],
            ],
            'underscore and nested key'       => [
                ['<meta property="og:image:secure_url" content="https://e.test/a.png">'],
                ['og:image:secure_url' => 'https://e.test/a.png'],
            ],
            'content before property'         => [
                ["<meta content='Hallo' property='og:locale'>"],
                ['og:locale' => 'Hallo'],
            ],
            'spaces around the equals sign'   => [
                ['<meta property = "og:locale" content = "de_DE" />'],
                ['og:locale' => 'de_DE'],
            ],
            'several tags in one chunk'       => [
                ["<meta property=\"og:title\" content=\"A\">\n<meta property=\"og:site_name\" content=\"B\">"],
                ['og:title' => 'A', 'og:site_name' => 'B'],
            ],
            'key and entities are normalised' => [
                ['<meta property="OG:Site_Name" content="Foo &amp; Bar">'],
                ['og:site_name' => 'Foo & Bar'],
            ],
            'non-og and non-meta are ignored' => [
                ['<meta name="description" content="x">', '<link rel="canonical" href="y">', 'og:title'],
                [],
            ],
            'non-string chunks are skipped'   => [
                [['not a string'], '<meta property="og:title" content="T">'],
                ['og:title' => 'T'],
            ],
        ];
    }

    /**
     * @param   array  $chunks    The head data 'custom' entries.
     * @param   array  $expected  The expected og map.
     *
     * @return  void
     */
    #[DataProvider('customChunks')]
    public function testParseCustomOpenGraph(array $chunks, array $expected): void
    {
        $this->assertSame($expected, MetaWriter::parseCustomOpenGraph($chunks));
    }

    /**
     * The canonical link as it sits in the head data: Joomla's SEF plugin stores it
     * HTML-escaped, other code stores it as a plain URL.
     *
     * @return  array<string, array{0: string, 1: string}>
     */
    public static function canonicalLinks(): array
    {
        $plain = 'https://e.test/index.php?option=com_content&view=article&utm_source=a&copy=1';

        return [
            'escaped by the SEF plugin' => [
                'https://e.test/index.php?option=com_content&amp;view=article&amp;utm_source=a&amp;copy=1',
                $plain,
            ],
            'plain URL is kept'         => [$plain, $plain],
            'entity-like parameter names are not decoded' => [
                'https://e.test/?a=1&copy=2&reg=3&lt=4',
                'https://e.test/?a=1&copy=2&reg=3&lt=4',
            ],
        ];
    }

    #[DataProvider('canonicalLinks')]
    public function testCanonicalFromLinks(string $href, string $expected): void
    {
        $links = [
            'https://e.test/favicon.ico' => ['relation' => 'icon', 'relType' => 'rel'],
            $href                        => ['relation' => 'canonical', 'relType' => 'rel'],
        ];

        $this->assertSame($expected, MetaWriter::canonicalFromLinks($links));
    }

    /**
     * Raw head chunks, the og:* keys the plugin is about to write, what must remain.
     *
     * @return  array<string, array{0: string[], 1: string[], 2: string[]}>
     */
    public static function replacedTags(): array
    {
        $title = '<meta property="og:title" content="Foreign">';
        $link  = '<link rel="author" href="/a">';
        $video = '<meta property="og:video" content="/v.mp4">';

        return [
            'only the replaced key goes, the rest of the chunk stays' => [
                [$link . $title . $video],
                ['og:title'],
                [$link . $video],
            ],
            'a chunk left empty is dropped'                           => [[$title, $link], ['og:title'], [$link]],
            'image details go with the image'                         => [
                [
                    '<meta content="/f.png" property=\'og:image\'>',
                    '<meta property="og:image:secure_url" content="/f.png">',
                    '<meta property="og:image:width" content="100">',
                ],
                ['og:image'],
                [],
            ],
            'image details stay when the image is not replaced'       => [
                ['<meta property="og:image:width" content="100">'],
                ['og:title'],
                ['<meta property="og:image:width" content="100">'],
            ],
            'a longer key is another key'                             => [
                ['<meta property="og:locale:alternate" content="fr_FR">'],
                ['og:locale'],
                ['<meta property="og:locale:alternate" content="fr_FR">'],
            ],
            'angle bracket inside the content'                        => [
                ['<meta property="og:title" content="A > B">' . $link],
                ['og:title'],
                [$link],
            ],
            'text inside a script or comment is not a tag'            => [
                ['<script>var a = \'' . $title . '\';</script><!--' . $title . '-->' . $title],
                ['og:title'],
                ['<script>var a = \'' . $title . '\';</script><!--' . $title . '-->'],
            ],
        ];
    }

    #[DataProvider('replacedTags')]
    public function testRemoveCustomOpenGraph(array $chunks, array $keys, array $expected): void
    {
        $this->assertSame($expected, array_values(MetaWriter::removeCustomOpenGraph($chunks, $keys)));
    }

    public function testParsesContentWithAngleBracket(): void
    {
        $this->assertSame(
            ['og:title' => 'A > B'],
            MetaWriter::parseCustomOpenGraph(['<meta property="og:title" content="A > B">'])
        );
    }

    public function testParsesNameAttributeToo(): void
    {
        $this->assertSame(
            ['og:title' => 'Named'],
            MetaWriter::parseCustomOpenGraph([
                '<meta name="og:title" content="Named">',
                '<meta name="description" content="Not Open Graph">',
                '<meta data-name="og:image" content="/not-a-tag-key.png">',
            ])
        );
    }

    public function testRemovesNameVariant(): void
    {
        $this->assertSame(
            [],
            MetaWriter::removeCustomOpenGraph(['<meta name="og:title" content="Named">'], ['og:title'])
        );
    }

    public function testExistingOpenGraphPrefersPropertyOverName(): void
    {
        $metaTags = [
            'name'     => ['og:title' => 'by name', 'og:description' => 'only by name', 'twitter:card' => 'x'],
            'property' => ['og:title' => 'by property'],
        ];

        $this->assertEquals(
            ['og:title' => 'by property', 'og:description' => 'only by name'],
            MetaWriter::existingOpenGraph($metaTags, [])
        );
    }

    public function testExistingOpenGraphFromBothSources(): void
    {
        $metaTags = [
            'name'     => ['twitter:card' => 'summary'],
            'property' => [
                'og:image'       => 'https://e.test/meta.png',
                'og:image:width' => '100',
                'og:title'       => '  ',
                'fb:app_id'      => '1',
            ],
        ];
        $custom = [
            'og:image'     => 'https://e.test/raw.png',
            'og:title'     => 'Raw title',
            'og:image:alt' => ' Raw alt ',
            'og:locale'    => '',
        ];

        $this->assertEquals(
            [
                'og:image'       => 'https://e.test/meta.png',
                'og:image:width' => '100',
                'og:image:alt'   => 'Raw alt',
                'og:title'       => 'Raw title',
            ],
            MetaWriter::existingOpenGraph($metaTags, $custom)
        );
    }

    /**
     * The image in force, its width if known, the expected card.
     *
     * @return  array<string, array{0: string, 1: int|null, 2: string}>
     */
    public static function cards(): array
    {
        return [
            'no image'              => ['', null, 'summary'],
            'no image, stray width' => ['', 1200, 'summary'],
            'unknown size'          => ['https://cdn.example.com/a.jpg', null, 'summary_large_image'],
            'wide enough'           => ['https://e.test/a.jpg', 300, 'summary_large_image'],
            'small'                 => ['https://e.test/a.jpg', 299, 'summary'],
        ];
    }

    #[DataProvider('cards')]
    public function testTwitterCard(string $image, ?int $width, string $expected): void
    {
        $this->assertSame($expected, MetaWriter::twitterCard($image, $width));
    }

    public function testNoCanonicalLink(): void
    {
        $this->assertSame('', MetaWriter::canonicalFromLinks(['/x.css' => ['relation' => 'stylesheet']]));
    }
}
