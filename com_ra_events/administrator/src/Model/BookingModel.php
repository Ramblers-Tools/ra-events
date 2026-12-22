<?php

/**
 * @version    2.4.0
 * @package    com_ra_events
 * @author     Charlie Bigley <charlie@bigley.me.uk>
 * @copyright  2025 Charlie Bigley
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * 24/03/25 CB extra fields in getItem
 * 16/10/25 CB show custom fields
 * 11/12/26 CB validate: user_id must be an unblocked user with an RA profile (user picker has no option list)
 * 11/12/26 CB guests as on the site booking form (stored in #__ra_booking_guests, not partner);
 *             custom fields for a new booking once its event is known; getEvent for the view
 */

namespace Ramblers\Component\Ra_events\Administrator\Model;

// No direct access.
defined('_JEXEC') or die;

use \Joomla\CMS\Table\Table;
use \Joomla\CMS\Factory;
use \Joomla\CMS\Language\Text;
use \Joomla\CMS\Plugin\PluginHelper;
use \Joomla\CMS\MVC\Model\AdminModel;
use \Joomla\CMS\Helper\TagsHelper;
use \Joomla\CMS\Filter\OutputFilter;
use \Joomla\CMS\Event\Model;
use Joomla\CMS\Event\AbstractEvent;
use \Ramblers\Component\Ra_tools\Site\Helpers\ToolsHelper;
use Ramblers\Component\Ra_events\Site\Helpers\BookingHelper;

/**
 * Booking model.
 *
 * @since  2.0
 */
class BookingModel extends AdminModel {

    /**
     * @var    string  The prefix to use with controller messages.
     *
     * @since  2.0
     */
    protected $text_prefix = 'COM_RA_EVENTS';

    /**
     * @var    string  Alias to manage history control
     *
     * @since  2.0
     */
    public $typeAlias = 'com_ra_events.booking';

    /**
     * @var    null  Item data
     *
     * @since  2.0
     */
    protected $item = null;

    /**
     * @var    object|null  The booking's event (custom fields, guest settings), see getEvent
     */
    protected $event = null;

    /**
     * Returns a reference to the a Table object, always creating it.
     *
     * @param   string  $type    The table type to instantiate
     * @param   string  $prefix  A prefix for the table class name. Optional.
     * @param   array   $config  Configuration array for model. Optional.
     *
     * @return  Table    A database object
     *
     * @since   2.0
     */
    public function getTable($type = 'Bookings', $prefix = 'Administrator', $config = array()) {
        return parent::getTable($type, $prefix, $config);
    }

    /**
     * Method to get the record form.
     *
     * @param   array    $data      An optional array of data for the form to interogate.
     * @param   boolean  $loadData  True if the form is to load its own data (default case), false if not.
     *
     * @return  \JForm|boolean  A \JForm object on success, false on failure
     *
     * @since   2.0
     */
    public function getForm($data = array(), $loadData = true) {
        // Initialise variables.
        $app = Factory::getApplication();

        // Get the form.
        $form = $this->loadForm(
                'com_ra_events.booking',
                'booking',
                array(
                    'control' => 'jform',
                    'load_data' => $loadData
                )
        );

        if (empty($form)) {
            return false;
        }
        $event = $this->getEvent();

//        $event_id = Factory::getApplication()->getUserState('com_ra_events.bookingform.event_id', 0);
//        $user_id = Factory::getApplication()->getUserState('com_ra_events.bookingform.user_id', 0);
//        $message = 'model: event=' . $event->id . ', booking1=' . $event->booking1 . ', id=' . $id;
//        Factory::getApplication()->enqueueMessage($message, 'info');
//        // see https://manual.joomla.org/docs/general-concepts/forms/manipulating-forms/
        if (is_null($event) || (string) $event->booking1 === '') {
            $form->removeField('custom1');
        } else {
            $xml = $this->buildField(1, $event->booking1, $event->booking1_hint);
            $form->setField($xml);
        }
        if (is_null($event) || (string) $event->booking2 === '') {
            $form->removeField('custom2');
        } else {
            $xml = $this->buildField(2, $event->booking2, $event->booking2_hint);
            $form->setField($xml);
        }
        return $form;
    }

    /**
     * Method to get the data that should be injected in the form.
     *
     * @return  mixed  The data for the form.
     *
     * @since   2.0
     */
    protected function loadFormData() {
        // Check the session for previously entered form data.
        $data = Factory::getApplication()->getUserState('com_ra_events.edit.booking.data', array());

        if (empty($data)) {
            if ($this->item === null) {
                $this->item = $this->getItem();
            }

            $data = $this->item;
        }

        return $data;
    }

    /**
     * Method to get a single record.
     *
     * @param   integer  $pk  The id of the primary key.
     *
     * @return  mixed    Object on success, false on failure.
     *
     * @since   2.0
     */
    public function getItem($pk = null) {

        if ($item = parent::getItem($pk)) {
            if (isset($item->params)) {
                $item->params = json_encode($item->params);
            }
            if ($item->id > 0) {
                // Do any procesing on fields here if needed
                $helper = new ToolsHelper;
                $sql = 'SELECT e.title, p.preferred_name, ';
                $sql .= 'created.preferred_name AS `creator`, ';
                $sql .= 'confirmed.preferred_name AS `confirmor`, ';
                $sql .= 'cancelled.preferred_name AS `cancellor`';
                $sql .= 'FROM #__ra_bookings AS b ';
                $sql .= 'INNER JOIN  #__ra_events AS e ON e.id=b.event_id ';
                $sql .= 'INNER JOIN #__ra_profiles AS `p` ON `p`.id=b.user_id ';
                $sql .= 'LEFT JOIN #__ra_profiles AS `created` ON `created`.id=b.created_by ';
                $sql .= 'LEFT JOIN #__ra_profiles AS `confirmed` ON `confirmed`.id=b.confirmed_by ';
                $sql .= 'LEFT JOIN #__ra_profiles AS `cancelled` ON `cancelled`.id=b.cancelled_by ';
                $sql .= 'WHERE b.id=' . $item->id;
//            echo "$sql<br>";
                $extra = $helper->getItem($sql);

                $item->event = $extra->title;
                $item->preferred_name = $extra->preferred_name;
                $item->creator = $extra->creator;
                $item->confirmor = $extra->confirmor;
                $item->cancellor = $extra->cancellor;
            }
        }

        return $item;
    }

    /**
     * Method to duplicate an Booking
     *
     * @param   array  &$pks  An array of primary key IDs.
     *
     * @return  boolean  True if successful.
     *
     * @throws  Exception
     */
    public function duplicate(&$pks) {
        $app = Factory::getApplication();
        $user = $app->getIdentity();
        $dispatcher = $this->getDispatcher();

        // Access checks.
        if (!$user->authorise('core.create', 'com_ra_events')) {
            throw new \Exception(Text::_('JERROR_CORE_CREATE_NOT_PERMITTED'));
        }

        $context = $this->option . '.' . $this->name;

        // Include the plugins for the save events.
        PluginHelper::importPlugin($this->events_map['save']);

        $table = $this->getTable();

        foreach ($pks as $pk) {

            if ($table->load($pk, true)) {
                // Reset the id to create a new record.
                $table->id = 0;

                if (!$table->check()) {
                    throw new \Exception($table->getError());
                }


                // Create the before save event.
                $beforeSaveEvent = AbstractEvent::create(
                                $this->event_before_save,
                                [
                                    'context' => $context,
                                    'subject' => $table,
                                    'isNew' => true,
                                    'data' => $table,
                                ]
                );

                // Trigger the before save event.
                $dispatchResult = Factory::getApplication()->getDispatcher()->dispatch($this->event_before_save, $beforeSaveEvent);

                // Check if dispatch result is an array and handle accordingly
                $result = isset($dispatchResult['result']) ? $dispatchResult['result'] : [];

                // Proceed with your logic
                if (in_array(false, $result, true) || !$table->store()) {
                    throw new \Exception($table->getError());
                }

                // Trigger the after save event.
                Factory::getApplication()->getDispatcher()->dispatch(
                        $this->event_after_save,
                        AbstractEvent::create(
                                $this->event_after_save,
                                [
                                    'context' => $context,
                                    'subject' => $table,
                                    'isNew' => true,
                                    'data' => $table,
                                ]
                        )
                );
            } else {
                throw new \Exception($table->getError());
            }
        }

        // Clean cache
        $this->cleanCache();

        return true;
    }

    /**
     * Prepare and sanitise the table prior to saving.
     *
     * @param   Table  $table  Table Object
     *
     * @return  void
     *
     * @since   2.0
     */
    protected function prepareTable($table) {
        jimport('joomla.filter.output');

        if (empty($table->id)) {
            // Set ordering to the last item if not set
            if (@$table->ordering === '') {
                $db = $this->getDbo();
                $db->setQuery('SELECT MAX(ordering) FROM #__ra_bookings');
                $max = $db->loadResult();
                $table->ordering = $max + 1;
            }
        }
    }

    /**
     * The user_id field is a modal picker (rauser), so the form cannot check the value
     * against a list of options. Check it here instead.
     */
    public function validate($form, $data, $group = null) {
        $validData = parent::validate($form, $data, $group);
        if ($validData === false) {
            return false;
        }

        $userId = (int) ($validData['user_id'] ?? 0);
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
                ->select('COUNT(*)')
                ->from($db->quoteName('#__users', 'u'))
                ->innerJoin($db->quoteName('#__ra_profiles', 'p') . ' ON ' . $db->quoteName('p.id') . ' = ' . $db->quoteName('u.id'))
                ->where($db->quoteName('u.id') . ' = ' . $userId)
                ->where($db->quoteName('u.block') . ' = 0');
        $db->setQuery($query);
        if ($userId <= 0 || (int) $db->loadResult() !== 1) {
            $this->setError('Please select a user who is not blocked and has an RA profile.');
            return false;
        }

        return $validData;
    }

    /**
     * The booking's event: the one given, else from the booking being edited, or for a new
     * booking the event chosen on the form (once posted). Null if not yet known.
     */
    public function getEvent($event_id = 0) {
        $event_id = (int) $event_id;
        if ($event_id === 0 && $this->event !== null) {
            return $this->event ?: null;
        }
        $app = Factory::getApplication();
        $toolsHelper = new ToolsHelper;
        $id = $app->input->getInt('id', 0);
        if ($event_id > 0) {
            // given
        } elseif ($id > 0) {
            $event_id = (int) $toolsHelper->getValue('SELECT event_id FROM #__ra_bookings WHERE id=' . $id);
        } else {
            $posted = $app->input->get('jform', array(), 'array');
            $kept = (array) $app->getUserState('com_ra_events.edit.booking.data', array());
            $event_id = (int) ($posted['event_id'] ?? ($kept['event_id'] ?? 0));
        }
        $event = null;
        if ($event_id > 0) {
            $sql = 'SELECT id, booking1, booking1_hint, booking2, booking2_hint, ';
            $sql .= 'multi_guest_enabled, max_guests, max_bookings ';
            $sql .= 'FROM #__ra_events WHERE id=' . $event_id;
            $event = $toolsHelper->getItem($sql);
        }
        $this->event = $event ?: false;
        return $event;
    }

    /**
     * Save, handling guests as the site booking form does: for an event with multi-guest
     * booking, the guest names are posted as guest_count and guests[] (outside jform),
     * num_places becomes guests + 1 and partner is cleared; the names are stored in
     * #__ra_booking_guests. The admin may book beyond capacity, with a warning.
     */
    public function save($data) {
        $app = Factory::getApplication();
        // The event as saved (the form's event, which may differ from the one loaded)
        $event = $this->getEvent((int) ($data['event_id'] ?? 0));
        $guests = null;
        if (!is_null($event) && (int) $event->multi_guest_enabled === 1 && $app->input->getInt('guest_form', 0) === 1) {
            $guestCount = max(0, $app->input->getInt('guest_count', 0));
            $posted = array_map('trim', array_slice((array) $app->input->get('guests', array(), 'array'), 0, $guestCount));
            if ($guestCount > (int) $event->max_guests) {
                $this->setError('Too many guests: this event allows up to ' . (int) $event->max_guests);
                return false;
            }
            if (count(array_filter($posted, function ($n) {
                                return $n !== '';
                            })) < $guestCount) {
                $this->setError('All guest names must be given');
                return false;
            }
            $data['num_places'] = $guestCount + 1;
            $data['partner'] = '';
            $guests = $posted;
        } elseif ((int) ($data['num_places'] ?? 1) === 2 && trim((string) ($data['partner'] ?? '')) === '') {
            $this->setError('Name of second person must be given');
            return false;
        }

        if (!parent::save($data)) {
            return false;
        }
        $booking_id = (int) $this->getState($this->getName() . '.id');
        if ($guests !== null && $booking_id > 0) {
            $bookingHelper = new BookingHelper;
            $bookingHelper->saveGuests($booking_id, $guests);
        }
        if (!is_null($event) && $booking_id > 0) {
            $toolsHelper = new ToolsHelper;
            $sql = 'SELECT SUM(num_places) FROM #__ra_bookings WHERE event_id=' . (int) $event->id . ' AND state IN (0,1)';
            $active = (int) $toolsHelper->getValue($sql);
            if ($active > (int) $event->max_bookings) {
                $app->enqueueMessage('This event now has ' . $active . ' places booked, more than its '
                        . (int) $event->max_bookings . ' places', 'warning');
            }
        }
        return true;
    }

    private function buildField($num, $label, $description) {
        // Built with addAttribute so quotes or ampersands in the organiser's label/hint
        // cannot break the XML. filter="string" keeps spaces, digits and punctuation.
        $xml = new \SimpleXMLElement('<field/>');
        $xml->addAttribute('name', 'custom' . $num);
        $xml->addAttribute('type', 'text');
        $xml->addAttribute('filter', 'string');
        $xml->addAttribute('maxlength', '50');
        $xml->addAttribute('label', (string) $label);
        $xml->addAttribute('description', (string) $description);
        $xml->addAttribute('required', 'true');
        return $xml;
    }

}
