<?php
/**
 * @version    2.2.1
 * @package    com_ra_events
 * @author     Charlie Bigley <charlie@bigley.me.uk>
 * @copyright  2025 Charlie Bigley
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * 07/12/26 CB access restricted by ProfileAccessHelper
 */

namespace Ramblers\Component\Ra_events\Administrator\Controller;

\defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\FormController;
use Ramblers\Component\Ra_events\Administrator\Helper\ProfileAccessHelper;

/**
 * Profile controller class.
 *
 * @since  2.0
 */
class ProfileController extends FormController
{
	protected $view_list = 'profiles';

    /*
     * Only Super Users and members of the com_ra_members user group may manage profiles
     */
    public function execute($task) {
        if (!ProfileAccessHelper::canManageProfiles()) {
            throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }
        return parent::execute($task);
    }
}
