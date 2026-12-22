<?php

/*
 * Installation script for the RA Events package
 * 07/12/26 CB Created from pkg_ra_tools script
 *             Dependency checking (PHP, Joomla, com_ra_tools) moved here from the com_ra_events script
 *             Uses com_ra_tools ToolsHelper once com_ra_tools is known to be present
 *             Creates usergroup com_ra_events (child of Public, included in access level Special)
 * 11/12/26 CB requires com_ra_tools 4.5.3 (user picker for all groups, used by the booking forms)
 * 21/12/26 Claude fewer messages, as in pkg_ra_tools: one line per extension in the package (installed,
 *          updated from/to, or unchanged); progress messages removed, warnings and actions taken kept;
 *          Dashboard and Configure links go to the administrator
 */
\defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Table\Usergroup;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Ramblers\Component\Ra_tools\Site\Helpers\ToolsHelper;

class Pkg_Ra_eventsInstallerScript {

    private $minimumJoomlaVersion = '5.4';
    private $minimumPHPVersion = JOOMLA_MINIMUM_PHP;
    // TokenHelper (encrypted email tokens) and PersonHelper are required
    private $minimumToolsVersion = '4.5.3';
    /** @var array  name => version of the package and each extension in it, read in preflight */
    private $versionsBefore = [];

    // Users in this group are given access to RA Events (see com_ra_tools Access permissions)
    private const USERGROUP = 'com_ra_events';

    private function getDatabase(): DatabaseInterface {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }

    /*
     * Creates the usergroup for RA Events, if not already present, as a child of Public,
     * and makes sure it is included in the access level Special (as checked by com_ra_tools System).
     * An existing group is never moved or renamed. Problems are reported but never stop the install.
     * Reports only what it changes.
     */
    private function ensureUsergroup(): void {
        try {
            $db = $this->getDatabase();
            $title = self::USERGROUP;
            $query = $db->getQuery(true)
                    ->select($db->quoteName('id'))
                    ->from($db->quoteName('#__usergroups'))
                    ->where($db->quoteName('title') . ' = ' . $db->quote($title));
            $groupId = (int) $db->setQuery($query)->loadResult();

            if ($groupId < 1) {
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

    /** A button built by ToolsHelper, or a plain link if it can't be loaded */
    private function button(string $url, string $text, string $colour = ''): string {
        try {
            if (class_exists(ToolsHelper::class)) {
                return (new ToolsHelper())->buildButton($url, $text, 0, $colour);
            }
        } catch (\Throwable $e) {
            // fall through to a plain link
        }

        return '<a href="' . htmlspecialchars(Uri::root(true) . '/' . $url, ENT_QUOTES, 'UTF-8') . '">'
                . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</a>';
    }

    /**
     * The package and each extension it installs, with the version Joomla has recorded for it
     * (null if it isn't installed). Names as in the package manifest: com_ra_events, mod_ra_events,
     * plg_ra_events, plg_ra_eventscli.
     *
     * @return  array  name => version|null, the package first
     */
    private function packageVersions($parent): array {
        $versions = ['pkg_ra_events' => $this->extensionVersion('package', '', 'pkg_ra_events')];
        $manifest = method_exists($parent, 'getManifest') ? $parent->getManifest() : null;
        if (!$manifest instanceof \SimpleXMLElement || !isset($manifest->files->file)) {
            return $versions;
        }
        foreach ($manifest->files->file as $file) {
            $type = (string) $file['type'];
            $id = (string) $file['id'];
            $folder = (string) $file['group'];
            $element = $id;
            if ($type === 'plugin') {
                // plg_ra_events (webservices) and plg_ra_eventscli (console) are elements ra_events and ra_eventscli
                $element = preg_replace('/^plg_(' . preg_quote($folder, '/') . '_)?/', '', $id);
            }
            $versions[$id] = $this->extensionVersion($type, $folder, $element);
        }

        return $versions;
    }

    /** The version in an extension's manifest cache, or null if it isn't installed */
    private function extensionVersion(string $type, string $folder, string $element): ?string {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
                ->select($db->quoteName('manifest_cache'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = :type')
                ->where($db->quoteName('element') . ' = :element')
                ->bind(':type', $type, ParameterType::STRING)
                ->bind(':element', $element, ParameterType::STRING);
        if ($type === 'plugin') {
            $query->where($db->quoteName('folder') . ' = :folder')->bind(':folder', $folder, ParameterType::STRING);
        }
        $cache = $db->setQuery($query)->loadResult();
        if ($cache === null) {
            return null;
        }
        $data = json_decode((string) $cache);

        return is_object($data) && isset($data->version) ? (string) $data->version : '';
    }

    /** One message for each extension: installed at, updated from/to, or unchanged at */
    private function reportVersions($parent): void {
        foreach ($this->packageVersions($parent) as $name => $after) {
            $before = $this->versionsBefore[$name] ?? null;
            if ($after === null) {
                $this->message($name . ' is not installed', 'warning');
            } elseif ($before === null) {
                $this->message($name . ' installed at ' . $after);
            } elseif ($before === $after) {
                $this->message($name . ' unchanged at ' . $after);
            } else {
                $this->message($name . ' updated from ' . $before . ' to ' . $after);
            }
        }
    }

    public function install($parent): bool {
        return true;
    }

    public function uninstall($parent): bool {
        $version = $this->extensionVersion('component', '', 'com_ra_events');
        $this->message('RA Events uninstalled (com_ra_events ' . ($version ?: 'version not recorded') . ')');

        return true;
    }

    public function update($parent): bool {
        return true;
    }

    public function postflight($type, $parent) {
        if ($type == 'uninstall') {
            return true;
        }

        // One line per extension
        $this->reportVersions($parent);

        $this->ensureUsergroup();

        $this->message('<b>Useful links</b><br>'
                . $this->button('administrator/index.php?option=com_ra_tools&view=dashboard', 'Dashboard', 'granite') . '<br>'
                . $this->button('administrator/index.php?option=com_config&view=component&component=com_ra_events', 'Configure'));
        return true;
    }

    public function preflight($type, $parent): bool {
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
        if (!ComponentHelper::isEnabled('com_ra_tools') || !class_exists(ToolsHelper::class)) {
            return $this->fail('RA Events requires the enabled component com_ra_tools.');
        }
        $toolsVersion = $this->extensionVersion('component', '', 'com_ra_tools');
        if (!$toolsVersion || version_compare($toolsVersion, $this->minimumToolsVersion, '<')) {
            return $this->fail('RA Events requires com_ra_tools version ' . $this->minimumToolsVersion
                    . ' or later; found ' . ($toolsVersion ?: 'no readable version') . '.');
        }

        // Versions before anything is installed, for the summary in postflight
        $this->versionsBefore = $this->packageVersions($parent);

        return true;
    }

}
