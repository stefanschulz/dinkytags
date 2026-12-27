<?php

/**
 * @package     TheLoom.Plugin
 * @subpackage  System.DinkyTags
 *
 * @copyright   Copyright (C) 2026 The Loom / Stefan Schulz. All rights reserved.
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 */

namespace TheLoom\Plugin\System\DinkyTags\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TheLoom\Plugin\System\DinkyTags\Helper\ContextDetector;

final class ContextDetectorTest extends TestCase
{
    /**
     * The plugin params in every shape an installation can have them.
     *
     * @return  array<string, array{0: array, 1: string[]}>
     */
    public static function storedViews(): array
    {
        return [
            'nothing stored at all'                  => [[], ContextDetector::CONTEXTS],
            'fresh install stores a comma list'      => [['enabled_views' => 'article,home'], ['article', 'home']],
            'saved form stores an array'             => [['enabled_views' => ['category']], ['category']],
            'all unticked, saved now'                => [['enabled_views' => ['']], []],
            'all unticked, saved by 1.1.2 or older'  => [['debug' => '1'], []],
            'placeholder entry next to real choices' => [['enabled_views' => ['', 'other']], ['other']],
        ];
    }

    /**
     * option, view, id of the request; the home menu item's query when the active
     * menu item is the front page, else null; the expected context.
     *
     * @return  array<string, array{0: string, 1: string, 2: int, 3: array|null, 4: string}>
     */
    public static function requests(): array
    {
        $blog     = ['option' => 'com_content', 'view' => 'category', 'layout' => 'blog', 'id' => '2'];
        $contact  = ['option' => 'com_contact', 'view' => 'contact', 'id' => '1'];
        $featured = ['option' => 'com_content', 'view' => 'featured'];

        return [
            'category blog as front page'       => ['com_content', 'category', 2, $blog, 'home'],
            'other category under home item'    => ['com_content', 'category', 8, $blog, 'category'],
            'article under home item'           => ['com_content', 'article', 1, $blog, 'article'],
            'article as front page'             => [
                'com_content',
                'article',
                1,
                ['option' => 'com_content', 'view' => 'article', 'id' => '1'],
                'article',
            ],
            'contact as front page'             => ['com_contact', 'contact', 1, $contact, 'home'],
            'other contact under home item'     => ['com_contact', 'contact', 2, $contact, 'other'],
            'featured front page'               => ['com_content', 'featured', 0, $featured, 'home'],
            'archive under home item'           => ['com_content', 'archive', 0, $featured, 'other'],
            'all categories under home item'    => ['com_content', 'categories', 0, $featured, 'other'],
            'category under home item'          => ['com_content', 'category', 2, $featured, 'category'],
            'no option at all'                  => ['', '', 0, $featured, 'home'],
            'featured view with its own item'   => ['com_content', 'featured', 0, null, 'featured'],
            'category with its own item'        => ['com_content', 'category', 2, null, 'category'],
            'unrelated page'                    => ['com_users', 'login', 0, null, 'other'],
        ];
    }

    #[DataProvider('requests')]
    public function testClassify(string $option, string $view, int $id, ?array $homeQuery, string $expected): void
    {
        $this->assertSame($expected, ContextDetector::classify($option, $view, $id, $homeQuery));
    }

    #[DataProvider('storedViews')]
    public function testEnabledViews(array $params, array $expected): void
    {
        $this->assertSame($expected, ContextDetector::enabledViews($params));
    }
}
