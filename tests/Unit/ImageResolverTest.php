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
use TheLoom\Plugin\System\DinkyTags\Helper\ImageResolver;

/**
 * Only the parts of ImageResolver that never reach Joomla's Uri are exercised here:
 * firstImageSrc() in full, and resolve() for empty input and for an already-absolute
 * remote URL. The root-relative and protocol-relative branches need Uri::root() /
 * Uri::getInstance() and are covered by the .docker stack.
 */
final class ImageResolverTest extends TestCase
{
    /**
     * @return  array<string, array{0: array<int, string>, 1: string|null}>
     */
    public static function firstImageCases(): array
    {
        return [
            'src in the first chunk'        => [['<p><img src="images/a.jpg"></p>'], 'images/a.jpg'],
            'first img of several wins'     => [['<img src="one.jpg"> text <img src="two.jpg">'], 'one.jpg'],
            'single quotes'                 => [["<img alt='x' src='images/b.png'>"], 'images/b.png'],
            'attributes around src'         => [['<img class="lead" src="c.webp" loading="lazy">'], 'c.webp'],

            // Chunks are scanned in order: fulltext, then introtext.
            'falls through to next chunk'   => [['<p>no image here</p>', '<img src="intro.jpg">'], 'intro.jpg'],
            'empty chunk is skipped'        => [['', '<img src="second.jpg">'], 'second.jpg'],
            'first chunk with an image wins' => [['<img src="full.jpg">', '<img src="intro.jpg">'], 'full.jpg'],

            // The src attribute is HTML-decoded (query separators, entities).
            'entity-decoded src'           => [['<img src="p.php?a=1&amp;b=2">'], 'p.php?a=1&b=2'],

            'data URI is passed over'      => [['<img src="data:image/png;base64,iVBO"><img src="a.jpg">'], 'a.jpg'],
            'only a data URI in a chunk'   => [['<img src="DATA:image/gif;base64,R0lG">', '<img src="b.jpg">'], 'b.jpg'],
            'data-src is not src'          => [['<img src="images/a.jpg" data-src="images/b.png">'], 'images/a.jpg'],
            'lazy image without src'       => [['<img data-src="b.png"><img src="a.jpg">'], 'a.jpg'],
            'commented-out image'          => [["<!--\n<img src=\"b.png\">\n--><img src=\"a.jpg\">"], 'a.jpg'],
            'empty src is passed over'     => [['<img src=""><img src="a.jpg">'], 'a.jpg'],
            'other quote inside the value' => [['<img src="it\'s.jpg">'], "it's.jpg"],

            'no image anywhere'            => [['<p>text</p>', 'more <b>text</b>'], null],
            'no chunks at all'            => [[], null],
        ];
    }

    #[DataProvider('firstImageCases')]
    public function testFirstImageSrc(array $chunks, ?string $expected): void
    {
        $this->assertSame($expected, ImageResolver::firstImageSrc(...$chunks));
    }

    /**
     * The local reference, the site's base path (Uri::root(true)), the expected path
     * relative to the site root.
     *
     * @return  array<string, array{0: string, 1: string, 2: string}>
     */
    public static function relativePaths(): array
    {
        return [
            'subfolder install, path includes it' => ['/joomla/images/a.jpg', '/joomla', 'images/a.jpg'],
            'relative path'                       => ['images/a.jpg', '/joomla', 'images/a.jpg'],
            'root-relative without the folder'    => ['/images/a.jpg', '/joomla', 'images/a.jpg'],
            'folder name is only a prefix'        => ['/joomlaimages/a.jpg', '/joomla', 'joomlaimages/a.jpg'],
            'relative folder of the same name'    => ['joomla/a.jpg', '/joomla', 'joomla/a.jpg'],
            'site in the web root'                => ['/images/a.jpg', '', 'images/a.jpg'],
        ];
    }

    #[DataProvider('relativePaths')]
    public function testRelativePath(string $value, string $basePath, string $expected): void
    {
        $this->assertSame($expected, ImageResolver::relativePath($value, $basePath));
    }

    /**
     * @return  array<string, array{0: string, 1: string}>
     */
    public static function encodeCases(): array
    {
        $encoded = 'images/Mein%20Bild%20%C3%BC.jpg';

        return [
            'spaces and umlauts'            => ['images/Mein Bild ü.jpg', $encoded],
            'already encoded, not twice'    => [$encoded, $encoded],
            'partly encoded'                => ['images/Mein%20Bild ü.jpg', $encoded],
            'plain path is unchanged'       => ['images/sub-dir/a_b.v2~1.jpg', 'images/sub-dir/a_b.v2~1.jpg'],
            'query is left as it is'        => ['images/a b.jpg?v=1&t=%20', 'images/a%20b.jpg?v=1&t=%20'],
            'a literal percent sign'        => ['images/100%.jpg', 'images/100%25.jpg'],
            'a plus sign is not a space'    => ['images/a+b.jpg', 'images/a%2Bb.jpg'],
        ];
    }

    #[DataProvider('encodeCases')]
    public function testEncodePath(string $reference, string $expected): void
    {
        $this->assertSame($expected, ImageResolver::encodePath($reference));
    }

    /**
     * @return  array<string, array{0: string|null, 1: array{url:string,width:int|null,height:int|null}|null}>
     */
    public static function resolveCases(): array
    {
        $none = null;

        return [
            'null is nothing'             => [null, $none],
            'empty is nothing'            => ['', $none],
            'whitespace is nothing'      => ['   ', $none],
            'only the # suffix'          => ['#joomlaImage://x', $none],
            'data URI is nothing'        => ['data:image/png;base64,iVBORw0KGgo=', $none],

            'plain remote url'           => [
                'https://cdn.example.com/og.png',
                ['url' => 'https://cdn.example.com/og.png', 'width' => null, 'height' => null],
            ],
            'http is also remote'        => [
                'http://example.com/a.jpg',
                ['url' => 'http://example.com/a.jpg', 'width' => null, 'height' => null],
            ],
            'scheme case is preserved'   => [
                'HTTPS://Example.com/A.JPG',
                ['url' => 'HTTPS://Example.com/A.JPG', 'width' => null, 'height' => null],
            ],
            'surrounding whitespace'     => [
                '  https://example.com/a.jpg  ',
                ['url' => 'https://example.com/a.jpg', 'width' => null, 'height' => null],
            ],
            // Joomla appends its image-attributes descriptor after a #; drop from the first #.
            'joomlaImage suffix removed' => [
                'https://example.com/a.jpg#joomlaImage://local-images/a.jpg?width=1200&height=630',
                ['url' => 'https://example.com/a.jpg', 'width' => null, 'height' => null],
            ],
        ];
    }

    #[DataProvider('resolveCases')]
    public function testResolve(?string $raw, ?array $expected): void
    {
        $this->assertSame($expected, ImageResolver::resolve($raw));
    }
}
