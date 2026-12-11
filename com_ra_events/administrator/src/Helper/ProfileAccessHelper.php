<?php

/**
 * @package    com_ra_events
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 *
 * Who may create and maintain Users / Profiles from RA Events (back end).
 * Also used by the RA Tools dashboard to decide whether to show the link.
 *
 * 07/12/26 CB created
 */

namespace Ramblers\Component\Ra_events\Administrator\Helper;

\defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

class ProfileAccessHelper {

    // Members of this Joomla user group (or of a group within it) may manage profiles
    public const ACCESS_GROUP = 'com_ra_members';

    /*
     * True if the current user is a Super User, or a member of ACCESS_GROUP.
     * Always false if RA MailMan is installed and enabled, since it maintains Users itself
     */
    public static function canManageProfiles(): bool {
        if (ComponentHelper::isEnabled('com_ra_mailman')) {
            return false;
        }
        $user = Factory::getApplication()->getIdentity();
        if (!$user || $user->guest) {
            return false;
        }
        if ($user->authorise('core.admin')) {
            return true;
        }
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
                ->select($db->quoteName('id'))
                ->from($db->quoteName('#__usergroups'))
                ->where($db->quoteName('title') . ' = ' . $db->quote(self::ACCESS_GROUP));
        $groupId = (int) $db->setQuery($query)->loadResult();
        if ($groupId < 1) {
            return false;
        }
        return in_array($groupId, array_map('intval', $user->getAuthorisedGroups()), true);
    }

    /*
     * True if the link to the list of Profiles should be shown on the dashboard
     */
    public static function showProfilesLink(): bool {
        return self::canManageProfiles();
    }

}
