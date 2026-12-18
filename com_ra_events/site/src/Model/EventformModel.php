<?php

/**
 * @version    1.0.0
 * @package    com_ra_events
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * 25/08/26 RH created - front-end event create/edit for organisers
 * 18/12/26 RH Event managers ("Create events for another organiser" permission) choose the
 *             organiser with the RA Tools contact picker, and may edit events they created for someone else
 * 18/12/26 RH "Publish events without review" permission: new events are published straight away
 */

namespace Ramblers\Component\Ra_events\Site\Model;

// No direct access.
defined('_JEXEC') or die;

use \Joomla\CMS\Factory;
use \Joomla\Utilities\ArrayHelper;
use \Joomla\CMS\Language\Text;
use \Joomla\CMS\Table\Table;
use \Joomla\CMS\MVC\Model\FormModel;
use \Joomla\CMS\Object\CMSObject;
use \Joomla\CMS\User\CurrentUserInterface;
use Ramblers\Component\Ra_events\Site\Helpers\EventsHelper;

/**
 * Front-end Event create/edit model.
 *
 * Organisers may create a new event, or edit an event they own (identified via
 * #__ra_events.contact_id -> #__contact_details.user_id). Users with the
 * core.edit ACL action may edit any event.
 *
 * @since  1.0.0
 */
class EventformModel extends FormModel implements CurrentUserInterface {

    private $item = null;

    /**
     * Returns the contact_id belonging to the current user, or 0 if they have none.
     *
     * @return  int
     */
    private function currentContactId() {
        $eventsHelper = new EventsHelper;
        $contact_id = $eventsHelper->lookupContactid();
        return is_null($contact_id) ? 0 : (int) $contact_id;
    }

    /**
     * Method to auto-populate the model state.
     *
     * @return  void
     */
    protected function populateState() {
        $app = Factory::getApplication('com_ra_events');

        if ($app->input->get('layout') == 'edit') {
            $id = $app->getUserState('com_ra_events.edit.event.id');
        } else {
            $id = $app->input->get('id');
            $app->setUserState('com_ra_events.edit.event.id', $id);
        }

        $this->setState('event.id', $id);
        $this->setState('params', $app->getParams());
    }

    /**
     * Method to get an item.
     *
     * @param   integer  $id  The id of the item to get.
     *
     * @return  object
     *
     * @throws  \Exception
     */
    public function getItem($id = null) {
        if ($this->item !== null) {
            return $this->item;
        }

        if (empty($id)) {
            $id = $this->getState('event.id');
        }

        $table = $this->getTable();
        $properties = $table->getProperties();
        $this->item = ArrayHelper::toObject($properties, CMSObject::class);

        if ($table->load($id) && !empty($table->id)) {
            $eventsHelper = new EventsHelper;
            if (!$eventsHelper->canEditEvent($table)) {
                throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
            }

            $properties = $table->getProperties(1);
            $this->item = ArrayHelper::toObject($properties, CMSObject::class);
        } else {
            // New event - step 1 (choose type) already recorded the type in userstate
            $this->item->event_type_id = (int) Factory::getApplication()->getUserState('com_ra_events.edit.event.type_id', 0);
            // The organiser picker (Event managers) starts on the user themselves
            $this->item->contact_id = $this->currentContactId();
        }

        return $this->item;
    }

    /**
     * Method to get the table.
     *
     * Reuses the administrator Event table - front-end saves go through the
     * same persistence/validation logic as admin-created events.
     *
     * @param   string  $type    Name of the Table class
     * @param   string  $prefix  Optional prefix for the table class name
     * @param   array   $config  Optional configuration array for Table object
     *
     * @return  Table|boolean
     */
    public function getTable($type = 'Event', $prefix = 'Administrator', $config = array()) {
        return parent::getTable($type, $prefix, $config);
    }

    /**
     * Method to check in an item.
     *
     * @param   integer  $id  The id of the row to check in.
     *
     * @return  boolean
     */
    public function checkin($id = null) {
        $id = (!empty($id)) ? $id : (int) $this->getState('event.id');

        if ($id) {
            $table = $this->getTable();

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
     * @param   integer  $id  The id of the row to check out.
     *
     * @return  boolean
     */
    public function checkout($id = null) {
        $id = (!empty($id)) ? $id : (int) $this->getState('event.id');

        if ($id) {
            $table = $this->getTable();
            $user = $this->getCurrentUser();

            if (method_exists($table, 'checkout')) {
                if (!$table->checkout($user->get('id'), $id)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Method to get the event form.
     *
     * @param   array    $data      An optional array of data for the form to interrogate.
     * @param   boolean  $loadData  True if the form is to load its own data (default case), false if not.
     *
     * @return  \Joomla\CMS\Form\Form|boolean  A Form object on success, false on failure
     */
    public function getForm($data = array(), $loadData = true) {
        $form = $this->loadForm('com_ra_events.eventform', 'eventform', array(
            'control' => 'jform',
            'load_data' => $loadData
                )
        );

        if (empty($form)) {
            return false;
        }

        // Event managers choose the organiser; for everyone else it stays hidden
        // and save() sets it to their own contact
        $eventsHelper = new EventsHelper;
        if ($eventsHelper->canChooseOrganiser()) {
            $form->setField(new \SimpleXMLElement(
                    '<field name="contact_id" type="racontact" label="Organiser" required="true" filter="int" '
                    . 'description="The person organising this event: they can edit it and are the contact for bookings">'
                    . '<option value="">- Choose the organiser -</option></field>'));
        }

        return $form;
    }

    /**
     * Method to get the data that should be injected in the form.
     *
     * @return  array
     */
    protected function loadFormData() {
        $data = Factory::getApplication()->getUserState('com_ra_events.edit.event.data', array());

        if (empty($data)) {
            $data = $this->getItem();
        }

        return $data ? $data : array();
    }

    /**
     * Method to save the form data.
     *
     * New events are created unpublished (state=0) pending admin review - published
     * straight away for users with the "Publish events without review" permission -
     * always bookable, and are owned by the current user's own contact record -
     * contact_id is only taken from posted data for Event managers, and then only
     * a contact the organiser picker offers.
     *
     * @param   array  $data  The form data
     *
     * @return  int|boolean  The event id on success, false on failure
     *
     * @throws  \Exception
     */
    public function save($data) {
        $id = (!empty($data['id'])) ? (int) $data['id'] : 0;
        $user = $this->getCurrentUser();
        $ownContact = $this->currentContactId();

        $table = $this->getTable();

        // Event managers may give the event to another organiser - only a contact the
        // picker offers; anyone else's posted contact_id is ignored
        $eventsHelper = new EventsHelper;
        $chosenContact = 0;
        if ($eventsHelper->canChooseOrganiser()) {
            $chosenContact = (int) ($data['contact_id'] ?? 0);
            if ($chosenContact > 0 && !$eventsHelper->isOrganiserContact($chosenContact)) {
                Factory::getApplication()->enqueueMessage('Please choose an organiser from the list', 'error');
                return false;
            }
        }

        if ($id) {
            $table->load($id);

            if (!$eventsHelper->canEditEvent($table)) {
                throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
            }

            // Never let a posted contact_id/state/event_type_id hijack ownership,
            // bypass moderation, or change the type after step 1 has set it.
            $data['contact_id'] = ($chosenContact > 0) ? $chosenContact : $table->contact_id;
            $data['state'] = $table->state;
            $data['event_type_id'] = $table->event_type_id;
        } else {
            if ($chosenContact > 0) {
                $ownContact = $chosenContact;
            } elseif ($ownContact == 0) {
                throw new \Exception('You are not registered as a Contact, so cannot create an Event. Please contact the site administrator.', 403);
            }

            $type_id = (int) Factory::getApplication()->getUserState('com_ra_events.edit.event.type_id', 0);
            if ($type_id <= 0) {
                throw new \Exception('Please choose an event type first.', 400);
            }

            $data['contact_id'] = $ownContact;
            // Unpublished until an administrator reviews it, unless this user may publish directly
            $data['state'] = $eventsHelper->canPublishDirectly() ? 1 : 0;
            $data['event_type_id'] = $type_id;
        }

        // event_date_end only applies to Holiday/weekend events (id 4); EventTable::bind()
        // has no null-handling for this column, so an empty string would fail as an
        // invalid date. Drop it entirely for other types rather than posting ''.
        if ($data['event_type_id'] != 4 && array_key_exists('event_date_end', $data) && $data['event_date_end'] === '') {
            unset($data['event_date_end']);
        } elseif ($data['event_type_id'] == 4 && empty($data['event_date_end'])) {
            Factory::getApplication()->enqueueMessage('Last date is required for a Holiday/weekend event', 'error');
            return false;
        }

        $time = isset($data['event_time']) ? trim($data['event_time']) : '';
        if (!preg_match('/^([01][0-9]|2[0-3])[.:][0-5][0-9]$/', $time)) {
            Factory::getApplication()->enqueueMessage('Time must be entered as HH:MM (e.g. 19:00)', 'error');
            return false;
        }

        if (!$table->bind($data)) {
            Factory::getApplication()->enqueueMessage($table->getError(), 'error');
            return false;
        }

        if (!$table->check()) {
            Factory::getApplication()->enqueueMessage($table->getError(), 'error');
            return false;
        }

        try {
            if ($table->store() === true) {
                return $table->id;
            } else {
                Factory::getApplication()->enqueueMessage($table->getError(), 'error');
                return false;
            }
        } catch (\Exception $e) {
            Factory::getApplication()->enqueueMessage($e->getMessage(), 'error');
            return false;
        }
    }

    /**
     * Check if data can be saved.
     *
     * @return  bool
     */
    public function getCanSave() {
        $table = $this->getTable();

        return $table !== false;
    }

}
