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

final class LanguageTest extends TestCase
{
    /**
     * @return  array<string, array{0: string}>
     */
    public static function languages(): array
    {
        return ['en-GB' => ['en-GB'], 'de-DE' => ['de-DE']];
    }

    /**
     * The extension manager reads the .sys.ini, the edit form the .ini.
     */
    #[DataProvider('languages')]
    public function testDescriptionIsTheSameInBothFiles(string $tag): void
    {
        $base = \dirname(__DIR__, 2) . '/language/' . $tag . '/plg_system_dinkytags';
        $key  = 'PLG_SYSTEM_DINKYTAGS_XML_DESCRIPTION';

        $this->assertSame(
            parse_ini_file($base . '.ini', false, INI_SCANNER_RAW)[$key],
            parse_ini_file($base . '.sys.ini', false, INI_SCANNER_RAW)[$key]
        );
    }
}
