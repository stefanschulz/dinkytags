<?php

/**
 * @package     TheLoom.Plugin
 * @subpackage  System.DinkyTags
 *
 * @copyright   Copyright (C) 2026 The Loom / Stefan Schulz. All rights reserved.
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 */

namespace TheLoom\Plugin\System\DinkyTags\Tests\Unit;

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

    #[DataProvider('storedViews')]
    public function testEnabledViews(array $params, array $expected): void
    {
        $this->assertSame($expected, ContextDetector::enabledViews($params));
    }
}
