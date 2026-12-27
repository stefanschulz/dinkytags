<?php

/**
 * @package     TheLoom.Plugin
 * @subpackage  System.DinkyTags
 *
 * @copyright   Copyright (C) 2026 The Loom / Stefan Schulz. All rights reserved.
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * @link        https://www.the-loom.de
 */

namespace TheLoom\Plugin\System\DinkyTags\Field;

use Joomla\CMS\Form\Field\CheckboxesField;
use TheLoom\Plugin\System\DinkyTags\Helper\ContextDetector;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * The "Handle these views" checkboxes, which can be saved with nothing ticked.
 *
 * @since  1.2.0
 */
final class ViewsField extends CheckboxesField
{
    /**
     * @var    string
     * @since  1.2.0
     */
    protected $type = 'Views';

    /**
     * Attaches the field to the form.
     *
     * @param   \SimpleXMLElement  $element  The field definition.
     * @param   mixed              $value    The stored value, or the default.
     * @param   string|null        $group    The field group.
     *
     * @return  boolean
     *
     * @since   1.2.0
     */
    public function setup(\SimpleXMLElement $element, $value, $group = null)
    {
        // Up to 1.1.2 nothing was saved when nothing was ticked. Show that as it
        // is instead of falling back to the default.
        if (ContextDetector::enabledViews((array) $this->form->getData()->get('params')) === []) {
            $value = [''];
        }

        return parent::setup($element, $value, $group);
    }

    /**
     * Browsers omit unticked checkboxes; the empty entry keeps the key in the saved
     * params when none is ticked.
     *
     * @return  string
     *
     * @since   1.2.0
     */
    protected function getInput()
    {
        $name = htmlspecialchars($this->name, ENT_QUOTES, 'UTF-8');

        return '<input type="hidden" name="' . $name . '" value="">' . parent::getInput();
    }
}
