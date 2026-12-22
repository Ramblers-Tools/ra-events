<?php

/**
 * @version    2.1.0
 * @component  com_ra_events
 * @author     Charlie Bigley <webmaster@bigley.me.uk>
 * @copyright  2023 Charlie Bigley
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * 30/10/23 CB extend AdminModel, not ItemModel
 * 23/03/25 CB use getCurrentUser
 * 16/06/25 CB set up api site
 * 15/11/26 RH the organiser may open their own event while it's awaiting review
 * 18/12/26 RH an Event manager may open an event they created for someone else while it is awaiting review;
 *             users with "Publish events" may open any event awaiting review
 */

namespace Ramblers\Component\Ra_events\Site\Model;

// No direct access.
defined('_JEXEC') or die;

use \Joomla\CMS\Factory;
use \Joomla\Utilities\ArrayHelper;
use \Joomla\CMS\Language\Text;
use \Joomla\CMS\Table\Table;
use \Joomla\CMS\MVC\Model\ItemModel;
use \Joomla\CMS\Helper\TagsHelper;
use \Joomla\CMS\Object\CMSObject;
use \Joomla\CMS\User\CurrentUserInterface;
use \Joomla\CMS\User\UserFactoryInterface;
use Ramblers\Component\Ra_events\Site\Helpers\EventsHelper;
use Ramblers\Component\Ra_tools\Site\Helpers\ToolsHelper;

/**
 * Ra_events model.
 *
 * @since  1.0.1
 */
class EventModel extends ItemModel implements CurrentUserInterface {

    public $_item;

    /**
     * Method to auto-populate the model state.
     *
     * Note. Calling getState in this method will result in recursion.
     *
     * @return  void
     *
     * @since   1.0.1
     *
     * @throws Exception
     */
    protected function populateState() {
        $app = Factory::getApplication('com_ra_events');
        $user = $this->getCurrentUser();

        // Check published state
        if ((!$user->authorise('core.edit.state', 'com_ra_events')) && (!$user->authorise('core.edit', 'com_ra_events'))) {
            $this->setState('filter.published', 1);
            $this->setState('filter.archived', 2);
        }

        // Load state from the request userState on edit or from the passed variable on default
        if (Factory::getApplication()->input->get('layout') == 'edit') {
            $id = Factory::getApplication()->getUserState('com_ra_events.edit.event.id');
        } else {
            $id = Factory::getApplication()->input->get('id');
            Factory::getApplication()->setUserState('com_ra_events.edit.event.id', $id);
        }

        $this->setState('event.id', $id);

        // Load the parameters.
        $params = $app->getParams();
        $params_array = $params->toArray();

        if (isset($params_array['item_id'])) {
            $this->setState('event.id', $params_array['item_id']);
        }

        $this->setState('params', $params);
    }

    /**
     * Whether the current user is the organiser of an event, i.e. the event's
     * contact record is linked to their user account.
     *
     * @param   integer  $contact_id  The event's contact_id
     *
     * @return  boolean
     */
    protected function isManagedEvent($created_by) {
        // An Event manager can see the events they created for someone else, and
        // whoever publishes events can see all of them awaiting review
        $user = $this->getCurrentUser();
        if ($user->id > 0 && $user->authorise('ra_events.event.publish', 'com_ra_events')) {
            return true;
        }
        return $user->id > 0 && (int) $created_by === (int) $user->id
                && $user->authorise('ra_events.organiser.choose', 'com_ra_events');
    }

    protected function isOwnEvent($contact_id) {
        if ((int) $contact_id <= 0 || $this->getCurrentUser()->id <= 0) {
            return false;
        }
        $eventsHelper = new EventsHelper;
        return (int) $eventsHelper->lookupContactid() == (int) $contact_id;
    }

    /**
     * Method to get an object.
     *
     * @param   integer $id The id of the object to get.
     *
     * @return  mixed    Object on success, false on failure.
     *
     * @throws Exception
     */
    public function getItem($id = null) {
        if ($this->_item === null) {
            $this->_item = false;

            if (empty($id)) {
                $id = $this->getState('event.id');
            }

            // Get a level row instance.
            $table = $this->getTable();

            // Attempt to load the row.
            if ($table && $table->load($id)) {


                // Check published state.
                // The organiser may still open their own event while it's awaiting
                // review (state 0), e.g. straight after creating it.
                if ($published = $this->getState('filter.published')) {
                    if (isset($table->state) && $table->state != $published
                            && !($table->state == 0 && ($this->isOwnEvent($table->contact_id)
                                || $this->isManagedEvent($table->created_by)))) {
                        throw new \Exception(Text::_('COM_RA_EVENTS_ITEM_NOT_LOADED'), 403);
                    }
                }

                // Convert the Table to a clean CMSObject.
                $properties = $table->getProperties(1);
                $this->_item = ArrayHelper::toObject($properties, CMSObject::class);
            }

            if (empty($this->_item)) {
                throw new \Exception(Text::_('COM_RA_EVENTS_ITEM_NOT_LOADED'), 404);
            }
        }


        $container = \Joomla\CMS\Factory::getContainer();

        $userFactory = $container->get(UserFactoryInterface::class);

        if (isset($this->_item->created_by)) {
            $user = $userFactory->loadUserById($this->_item->created_by);
            $this->_item->created_by_name = $user->name;
        }

        $container = \Joomla\CMS\Factory::getContainer();

        $userFactory = $container->get(UserFactoryInterface::class);

        if (isset($this->_item->modified_by)) {
            $user = $userFactory->loadUserById($this->_item->modified_by);
            $this->_item->modified_by_name = $user->name;
        }
        /*
          if (isset($this->_item->event_type_id) && $this->_item->event_type_id != '') {
          if (is_object($this->_item->event_type_id)) {
          $this->_item->event_type_id = ArrayHelper::fromObject($this->_item->event_type_id);
          }

          $values = (is_array($this->_item->event_type_id)) ? $this->_item->event_type_id : explode(',', $this->_item->event_type_id);

          $textValue = array();

          foreach ($values as $value) {
          $db = $this->getDbo();
          $query = $db->getQuery(true);

          $query
          ->select('`description`')
          ->from($db->quoteName('#__ra_event_types'))
          ->where($db->quoteName('id') . ' = ' . $db->quote($value));

          $db->setQuery($query);
          $results = $db->loadObject();

          if ($results) {
          $textValue[] = $results->description;
          }
          }

          $this->_item->event_type = !empty($textValue) ? implode(', ', $textValue) : $this->_item->event_type_id;
          }
         */
        return $this->_item;
    }

    /**
     * Get an instance of Table class
     *
     * @param   string $type   Name of the Table class to get an instance of.
     * @param   string $prefix Prefix for the table class name. Optional.
     * @param   array  $config Array of configuration values for the Table object. Optional.
     *
     * @return  Table|bool Table if success, false on failure.
     */
    public function getTable($type = 'Event', $prefix = 'Administrator', $config = array()) {
        return parent::getTable($type, $prefix, $config);
    }

    /**
     * Get the id of an item by alias
     * @param   string $alias Item alias
     *
     * @return  mixed
     *
     * @deprecated  No replacement
     */
    public function getItemIdByAlias($alias) {
        $table = $this->getTable();
        $properties = $table->getProperties();
        $result = null;
        $aliasKey = null;
        if (method_exists($this, 'getAliasFieldNameByView')) {
            $aliasKey = $this->getAliasFieldNameByView('event');
        }


        if (key_exists('alias', $properties)) {
            $table->load(array('alias' => $alias));
            $result = $table->id;
        } elseif (isset($aliasKey) && key_exists($aliasKey, $properties)) {
            $table->load(array($aliasKey => $alias));
            $result = $table->id;
        }

        return $result;
    }

    /**
     * Method to check in an item.
     *
     * @param   integer $id The id of the row to check out.
     *
     * @return  boolean True on success, false on failure.
     *
     * @since   1.0.1
     */
    public function checkin($id = null) {
        // Get the id.
        $id = (!empty($id)) ? $id : (int) $this->getState('event.id');

        if ($id) {
            // Initialise the table
            $table = $this->getTable();

            // Attempt to check the row in.
            if (method_exists($table, 'checkin')) {
                if (!$table->checkin($id)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Method to check out an item for editing.
     *
     * @param   integer $id The id of the row to check out.
     *
     * @return  boolean True on success, false on failure.
     *
     * @since   1.0.1
     */
    public function checkout($id = null) {
        // Get the user id.
        $id = (!empty($id)) ? $id : (int) $this->getState('event.id');

        if ($id) {
            // Initialise the table
            $table = $this->getTable();

            // Get the current user object.
            $user = Factory::getApplication()->getSession()->get('user');

            // Attempt to check the row out.
            if (method_exists($table, 'checkout')) {
                if (!$table->checkout($user->get('id'), $id)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Publish the element
     *
     * @param   int $id    Item id
     * @param   int $state Publish state
     *
     * @return  boolean
     */
    public function publish($id, $state) {
        $table = $this->getTable();

        $table->load($id);
        $table->state = $state;

        return $table->store();
    }

    /**
     * Method to delete an item
     *
     * @param   int $id Element id
     *
     * @return  bool
     */
    public function delete($id) {
        $table = $this->getTable();

        return $table->delete($id);
    }

}
