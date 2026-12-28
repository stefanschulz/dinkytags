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
use Joomla\Input\Input;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Classifies a frontend request into one of the contexts the plugin can describe.
 *
 * @since  1.0.0
 */
final class ContextDetector
{
    /**
     * Every context this plugin knows how to build tags for.
     *
     * @var    string[]
     * @since  1.0.0
     */
    public const CONTEXTS = ['article', 'category', 'featured', 'home', 'other'];

    /**
     * The contexts the stored plugin params switch on.
     *
     * With nothing ticked the form saves [''] (see Field\ViewsField). Up to 1.1.2
     * the key was missing in that case, so a missing key only means "everything"
     * when no params are stored at all: a fresh install always stores it.
     *
     * @param   array  $params  The plugin params.
     *
     * @return  string[]  A subset of self::CONTEXTS.
     *
     * @since   1.2.0
     */
    public static function enabledViews(array $params): array
    {
        if (!\array_key_exists('enabled_views', $params)) {
            return $params === [] ? self::CONTEXTS : [];
        }

        $views = $params['enabled_views'];

        // A fresh install stores the manifest default as a comma list.
        if (\is_string($views)) {
            $views = explode(',', $views);
        }

        return array_values(array_intersect(self::CONTEXTS, array_map('trim', (array) $views)));
    }

    /**
     * Returns the context for the current request.
     *
     * @param   SiteApplication  $app    The site application.
     * @param   Input            $input  The request input.
     *
     * @return  string  One of self::CONTEXTS.
     *
     * @since   1.0.0
     */
    public static function detect(SiteApplication $app, Input $input): string
    {
        $active = $app->getMenu()?->getActive();

        return self::classify(
            $input->getCmd('option'),
            $input->getCmd('view'),
            $input->getInt('id', 0),
            $active !== null && (int) ($active->home ?? 0) === 1 ? (array) $active->query : null
        );
    }

    /**
     * Classifies a request.
     *
     * The com_content article view is honoured first, so an article is `article` even
     * as the front page. Otherwise a request is `home` only when option, view and id
     * are exactly those of the home menu item: an archive, another category or another
     * contact rendered under the home Itemid is not the front page. Further query
     * variables such as the pagination offset do not matter.
     *
     * @param   string      $option     The component.
     * @param   string      $view       The view.
     * @param   integer     $id         The requested id, 0 when there is none.
     * @param   array|null  $homeQuery  Query of the active menu item if it is the home item, else null.
     *
     * @return  string  One of self::CONTEXTS.
     *
     * @since   1.2.0
     */
    public static function classify(string $option, string $view, int $id, ?array $homeQuery): string
    {
        $isHome = false;

        if ($homeQuery !== null) {
            $isHome = $option === ''
                ? $id === 0
                : $option === ($homeQuery['option'] ?? '')
                    && $view === ($homeQuery['view'] ?? '')
                    && $id === (int) ($homeQuery['id'] ?? 0);
        }

        if ($option === 'com_content') {
            if ($view === 'article') {
                return 'article';
            }

            if ($view === 'category') {
                return $isHome ? 'home' : 'category';
            }

            if ($view === 'featured') {
                return $isHome ? 'home' : 'featured';
            }
        }

        return $isHome ? 'home' : 'other';
    }
}
