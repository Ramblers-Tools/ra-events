<?php

/**
 * @version    2.1.1
 * @component  com_ra_events
 * @author     Charlie Bigley <webmaster@bigley.me.uk>
 * @copyright  2023 Charlie Bigley
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * 22/01/23 CB default for max_chars
 * 04/02/24 CB lookupContact
 * 01/12/24 CB only show group_code if show_group is set in component configuration
 * 02/12/24 CB change description to title
 * 19/02/25 CB set up $this->user from getCurrentUser
 * protected $layout;
 * 15/11/26 RH one shared ToolsHelper; canEditEvent() for the list's Edit links; fix lookupContact
 * 18/12/26 RH Edit link also for the Event manager who created the event for someone else, and
 *             for users with "Publish events" on events awaiting review
 *
 */

namespace Ramblers\Component\Ra_events\Site\View\Events;

// No direct access
defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use \Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use \Joomla\CMS\Factory;
use \Joomla\CMS\Language\Text;
use \Joomla\CMS\Router\Route;
use \Joomla\CMS\User\CurrentUserInterface;
use Ramblers\Component\Ra_events\Site\Helpers\EventsHelper;
use Ramblers\Component\Ra_tools\Site\Helpers\ToolsHelper;

/**
 * View class for a list of Ra_events.
 *
 * @since  1.0.1
 */
class HtmlView extends BaseHtmlView implements CurrentUserInterface {

    protected $attachment_folder;
    protected $canEditAll;
    protected $event_type_id;
    protected $event_type;
    protected $items;
    protected $layout;
    protected $max_chars;
    protected $menu_id;
    protected $ownContactId;

    /**
     * Event manager: may edit the events they created for another organiser
     *
     * @var  bool
     */
    protected $canChooseOrganiser = false;
    protected $pagination;
    protected $show_group;
    protected $state;
    protected $params;
    protected $toolsHelper;
    protected $user;

    /**
     * Display the view
     *
     * @param   string  $tpl  Template name
     *
     * @return void
     *
     * @throws Exception
     */
    public function display($tpl = null) {
        $app = Factory::getApplication();
        $this->user = $this->getCurrentUser();
        // Find the type of event
        $this->event_type_id = $app->input->getInt('event_type_id', '0');
        // Get the menu item id - we need this so view Event knows where to return to
        $this->menu_id = $app->input->getInt('Itemid');
        $this->layout = $app->input->getWord('layout');

        $this->state = $this->get('State');
        $this->items = $this->get('Items');
        $this->pagination = $this->get('Pagination');
        $this->params = $app->getParams('com_ra_events');
        $this->filterForm = $this->get('FilterForm');
        $this->activeFilters = $this->get('ActiveFilters');

        // Find the folder that holds booking slips etc
        $this->attachment_folder = 'images/com_ra_events';
        // Find the maximum number of characters to show from the details
        $this->max_chars = $this->params->get('events_max_chars', 500);

        $this->toolsHelper = new ToolsHelper;
        if ($this->event_type_id == 0) {
            $this->event_type = 'Event';
        } else {
            $sql = 'SELECT description FROM #__ra_event_types WHERE id=' . $this->event_type_id;
            $this->event_type = $this->toolsHelper->getValue($sql);
        }

        // Who may edit what: the same rule as the Edit Event button on the event
        // page and EventformModel - core.edit for any event, else the organiser
        // for their own. Looked up once here rather than per row.
        $this->canEditAll = $this->user->authorise('core.edit', 'com_ra_events');
        $this->canChooseOrganiser = $this->user->authorise('ra_events.organiser.choose', 'com_ra_events');
        $this->ownContactId = 0;
        if ($this->user->id > 0) {
            $eventsHelper = new EventsHelper;
            $this->ownContactId = (int) $eventsHelper->lookupContactid();
        }

        $menu_params = $app->getMenu()->getActive()->getParams();
//        var_dump($menu_params);
//
        // Check for errors.
        if (count($errors = $this->get('Errors'))) {
            throw new \Exception(implode("\n", $errors));
        }
        $this->show_group = ComponentHelper::getParams('com_ra_events')['show_group'];
        $this->_prepareDocument();
        parent::display($tpl);
    }

    /**
     * Prepares the document
     *
     * @return void
     *
     * @throws Exception
     */
    protected function _prepareDocument() {
        $app = Factory::getApplication();
        $menus = $app->getMenu();
        $title = null;

        // Because the application sets a default page title,
        // we need to get it from the menu item itself
        $menu = $menus->getActive();

        if ($menu) {
            $this->params->def('page_heading', $this->params->get('page_title', $menu->title));
        } else {
            $this->params->def('page_heading', Text::_('COM_RA_EVENTS_DEFAULT_PAGE_TITLE'));
        }

        $title = $this->params->get('page_title', '');

        if (empty($title)) {
            $title = $app->get('sitename');
        } elseif ($app->get('sitename_pagetitles', 0) == 1) {
            $title = Text::sprintf('JPAGETITLE', $app->get('sitename'), $title);
        } elseif ($app->get('sitename_pagetitles', 0) == 2) {
            $title = Text::sprintf('JPAGETITLE', $title, $app->get('sitename'));
        }

        $this->document->setTitle($title);

        if ($this->params->get('menu-meta_description')) {
            $this->document->setDescription($this->params->get('menu-meta_description'));
        }

        if ($this->params->get('menu-meta_keywords')) {
            $this->document->setMetadata('keywords', $this->params->get('menu-meta_keywords'));
        }

        if ($this->params->get('robots')) {
            $this->document->setMetadata('robots', $this->params->get('robots'));
        }
    }

    /**
     * Check if state is set
     *
     * @param   mixed  $state  State
     *
     * @return bool
     */
    public function getState($state) {
        return isset($this->state->{$state}) ? $this->state->{$state} : false;
    }

    public function lookupContact($contact_id) {
        $sql = 'SELECT name FROM #__contact_details WHERE id=' . (int) $contact_id;
        return $this->toolsHelper->getValue($sql);
    }

    /**
     * Whether the current user may edit this event: core.edit, or it's their own.
     *
     * @param   object  $item  A row from EventsModel::getItems()
     *
     * @return  boolean
     */
    public function canEditEvent($item) {
        if ($this->canEditAll) {
            return true;
        }
        if ($this->ownContactId > 0 && $this->ownContactId == (int) $item->contact_id) {
            return true;
        }
        // Whoever publishes events may tidy up one awaiting review
        if ((int) $item->state === 0 && $this->user->authorise('ra_events.event.publish', 'com_ra_events')) {
            return true;
        }
        // An Event manager edits the events they created for someone else
        return $this->canChooseOrganiser && (int) $item->created_by === (int) $this->user->id;
    }

    /**
     * HTML to follow an event's title in any of the list layouts: an "Awaiting
     * review" badge if it's unpublished (only the organiser's own events reach the
     * list unpublished - see EventsModel), and an Edit link if the user may edit it.
     *
     * @param   object  $item  A row from EventsModel::getItems()
     *
     * @return  string
     */
    public function titleExtras($item) {
        $html = '';
        if ($item->state != 1) {
            $html .= ' <span class="badge bg-warning text-dark">Awaiting review</span>';
        }
        if ($this->canEditEvent($item)) {
            $edit_target = 'index.php?option=com_ra_events&task=eventform.edit&id=' . (int) $item->id;
            $edit_target .= '&Itemid=' . (int) $this->menu_id;
            $html .= ' <a href="' . Route::_($edit_target) . '" title="Edit this event">';
            $html .= '<span class="icon-edit" aria-hidden="true"></span> Edit</a>';
        }
        return $html;
    }

}
