<?php

/*
 * Installation script for the RA Events package
 * 07/12/26 CB Created from pkg_ra_tools script
 *             Dependency checking (PHP, Joomla, com_ra_tools) moved here from the com_ra_events script
 *             Uses com_ra_tools ToolsHelper once com_ra_tools is known to be present
 *             Creates usergroup com_ra_events (child of Public, included in access level Special)
 * 11/12/26 CB requires com_ra_tools 4.5.3 (user picker for all groups, used by the booking forms)
 */
\defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Table\Usergroup;
use Joomla\Database\DatabaseInterface;
use Ramblers\Component\Ra_tools\Site\Helpers\ToolsHelper;

class Pkg_Ra_eventsInstallerScript {

    private $minimumJoomlaVersion = '5.4';
    private $minimumPHPVersion = JOOMLA_MINIMUM_PHP;
    // TokenHelper (encrypted email tokens) and PersonHelper are required
    private $minimumToolsVersion = '4.5.3';
    private $toolsHelper;

    // Users in this group are given access to RA Events (see com_ra_tools Access permissions)
    private const USERGROUP = 'com_ra_events';

    /*
     * Creates the usergroup for RA Events, if not already present, as a child of Public,
     * and makes sure it is included in the access level Special (as checked by com_ra_tools System).
     * An existing group is never moved or renamed. Problems are reported but never stop the install.
     */
    private function ensureUsergroup(): void {
        try {
            $db = Factory::getContainer()->get(DatabaseInterface::class);
            $title = self::USERGROUP;
            $query = $db->getQuery(true)
                    ->select($db->quoteName('id'))
                    ->from($db->quoteName('#__usergroups'))
                    ->where($db->quoteName('title') . ' = ' . $db->quote($title));
            $groupId = (int) $db->setQuery($query)->loadResult();

            if ($groupId > 0) {
                $this->message('Usergroup ' . $title . ' already present (id=' . $groupId . ')');
            } else {
                // Public is the root usergroup
                $query = $db->getQuery(true)
                        ->select($db->quoteName('id'))
                        ->from($db->quoteName('#__usergroups'))
                        ->where($db->quoteName('parent_id') . ' = 0');
                $publicId = (int) $db->setQuery($query, 0, 1)->loadResult();
                if ($publicId < 1) {
                    $this->message('Unable to find usergroup Public, so usergroup ' . $title . ' has not been created', 'warning');
                    return;
                }
                $table = new Usergroup($db);
                if (!$table->save(['title' => $title, 'parent_id' => $publicId])) {
                    $this->message('Unable to create usergroup ' . $title . ': ' . $table->getError(), 'warning');
                    return;
                }
                $groupId = (int) $table->id;
                $this->message('Created usergroup ' . $title . ' (id=' . $groupId . ')');
            }

            $query = $db->getQuery(true)
                    ->select($db->quoteName(['id', 'rules']))
                    ->from($db->quoteName('#__viewlevels'))
                    ->where($db->quoteName('title') . ' = ' . $db->quote('Special'));
            $level = $db->setQuery($query, 0, 1)->loadObject();
            if (!$level) {
                $this->message('Access level Special not found, so usergroup ' . $title . ' has not been added to it', 'warning');
                return;
            }
            $rules = json_decode((string) $level->rules, true);
            $rules = is_array($rules) ? array_map('intval', $rules) : [];
            if (!in_array($groupId, $rules, true)) {
                $rules[] = $groupId;
                $query = $db->getQuery(true)
                        ->update($db->quoteName('#__viewlevels'))
                        ->set($db->quoteName('rules') . ' = ' . $db->quote(json_encode(array_values($rules))))
                        ->where($db->quoteName('id') . ' = ' . (int) $level->id);
                $db->setQuery($query)->execute();
                $this->message('Usergroup ' . $title . ' added to access level Special');
            }
        } catch (\Throwable $exception) {
            $this->message('Unable to set up usergroup ' . self::USERGROUP . ': ' . $exception->getMessage(), 'warning');
        }
    }

    private function message(string $message, string $type = 'message'): void {
        Factory::getApplication()->enqueueMessage($message, $type);
    }

    private function fail(string $message): bool {
        $this->message($message, 'error');
        Log::add($message, Log::ERROR, 'jerror');

        return false;
    }

    /*
     * Returns the com_ra_tools ToolsHelper, or null if com_ra_tools is not available
     * (it cannot be used before preflight has checked for it, nor if it has been uninstalled)
     */
    private function tools(): ?ToolsHelper {
        if ($this->toolsHelper === null && class_exists(ToolsHelper::class)) {
            $this->toolsHelper = new ToolsHelper;
        }

        return $this->toolsHelper;
    }

    /*
     * Returns an object with component and db_version, or null if the component is not installed
     */
    private function versions(string $component) {
        $tools = $this->tools();
        if ($tools === null || !ComponentHelper::isEnabled($component)) {
            return null;
        }
        $versions = $tools->getVersions($component);

        return ($versions === false) ? null : $versions;
    }

    public function install($parent): bool {
        $this->message('Installing RA Events (pkg_ra_events)');

        return true;
    }

    public function uninstall($parent): bool {
        $versions = $this->versions('com_ra_events');
        $this->message('Uninstalling RA Events package (pkg_ra_events)'
                . ($versions ? '; component com_ra_events version ' . $versions->component
                        . ', component database version ' . ($versions->db_version ?: 'not recorded') : ''));

        return true;
    }

    public function update($parent): bool {
        $this->message('Updating RA Events (pkg_ra_events)');

        return true;
    }

    public function postflight($type, $parent) {
        $this->message('Postflight RA Events (pkg_ra_events)');

        if ($type == 'uninstall') {
            return true;
        }

        $this->ensureUsergroup();

        $versions = $this->versions('com_ra_events');
        $this->message('com_ra_events is now at ' . ($versions ? $versions->component : 'a version not recorded'));

        $tools = $this->tools();
        $this->message('<b>Useful links</b><br>'
                . $tools->buildButton('index.php?option=com_ra_tools&view=dashboard', 'Dashboard', false, 'granite') . '<br>'
                . $tools->buildButton('index.php?option=com_config&view=component&component=com_ra_events', 'Configure'));
        return true;
    }

    public function preflight($type, $parent): bool {
        $this->message('Preflight RA Events (type=' . $type . ')');
        if ($type == 'uninstall') {
            return true;
        }
        if (!empty($this->minimumPHPVersion) && version_compare(PHP_VERSION, $this->minimumPHPVersion, '<')) {
            return $this->fail(Text::sprintf('JLIB_INSTALLER_MINIMUM_PHP', $this->minimumPHPVersion));
        }
        if (!empty($this->minimumJoomlaVersion) && version_compare(JVERSION, $this->minimumJoomlaVersion, '<')) {
            return $this->fail(Text::sprintf('JLIB_INSTALLER_MINIMUM_JOOMLA', $this->minimumJoomlaVersion));
        }

        // RA Tools must be present and enabled, at the required version, for both install and update
        if (!ComponentHelper::isEnabled('com_ra_tools') || $this->tools() === null) {
            return $this->fail('RA Events requires the enabled component com_ra_tools.');
        }
        $tools = $this->versions('com_ra_tools');
        if ($tools === null || version_compare($tools->component, $this->minimumToolsVersion, '<')) {
            return $this->fail('RA Events requires com_ra_tools version ' . $this->minimumToolsVersion
                    . ' or later; found ' . ($tools ? $tools->component : 'no readable version') . '.');
        }
        $this->message('Version ' . $this->minimumToolsVersion . ' of com_ra_tools required; version ' . $tools->component . ' found');

        if ($type == 'install') {
            return true;
        }

        $versions = $this->versions('com_ra_events');
        if ($versions) {
            $this->message('com_ra_events already present, version ' . $versions->component
                    . ', database version ' . ($versions->db_version ?: 'not recorded'));
        }

        return true;
    }

}
