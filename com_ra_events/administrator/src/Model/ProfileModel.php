<?php

/**
 * @version    2.0.0
 * @package    com_ra_events
 * @author     Charlie Bigley <charlie@bigley.me.uk>
 * @copyright  2025 Charlie Bigley
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * 07/12/26 CB save: create / update users and profiles with com_ra_tools PersonHelper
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
use Ramblers\Component\Ra_tools\Site\Helpers\PersonHelper;

/**
 * Profile model.
 *
 * @since  2.0
 */
class ProfileModel extends AdminModel {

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
    public $typeAlias = 'com_ra_events.profile';

    /**
     * @var    null  Item data
     *
     * @since  2.0
     */
    protected $item = null;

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
    public function getTable($type = 'Profile', $prefix = 'Administrator', $config = array()) {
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
                'com_ra_events.profile',
                'profile',
                array(
                    'control' => 'jform',
                    'load_data' => $loadData
                )
        );

        if (empty($form)) {
            return false;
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
        $data = Factory::getApplication()->getUserState('com_ra_events.edit.profile.data', array());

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

            // Do any procesing on fields here if needed
        }

        return $item;
    }

    /**
     * Method to duplicate an Profile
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
     * Saves a profile. The id is that of the Joomla User record.
     *
     * For a new profile, the Joomla User is created (or, if a User already has this
     * email address and name, that User is used) and the profile is completed,
     * all with com_ra_tools PersonHelper.
     * For an existing profile, the profile is updated, together with the User's
     * name if it has been changed. The email address can only be changed in Users.
     *
     * @param   array  $data  The form data
     *
     * @return  boolean  True on success
     */
    public function save($data) {
        $app = Factory::getApplication();
        $user = $this->getCurrentUser();
        $personHelper = new PersonHelper;

        $id = !empty($data['id']) ? (int) $data['id'] : (int) $this->getState('profile.id');
        if ($id > 0) {
            $authorised = $user->authorise('core.edit', 'com_ra_events') || $user->authorise('core.edit.own', 'com_ra_events');
        } else {
            $authorised = $user->authorise('core.create', 'com_ra_events');
        }
        if ($authorised !== true) {
            throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $real_name = trim((string) ($data['real_name'] ?? ''));
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $profile = [
            'home_group' => strtoupper(trim((string) ($data['home_group'] ?? ''))),
            'preferred_name' => trim((string) ($data['preferred_name'] ?? '')),
            'state' => (int) ($data['state'] ?? 1),
        ];

        try {
            if ($id > 0) {
                $existing = $personHelper->findUserById($id);
                if (is_null($existing)) {
                    $app->enqueueMessage('User ' . $id . ' not found', 'error');
                    return false;
                }
                if ($email !== '' && strcasecmp($email, (string) $existing->email) !== 0) {
                    $app->enqueueMessage('The email address has not been changed: it can only be changed in Users', 'warning');
                }
                if ($real_name !== '' && strcmp($real_name, (string) $existing->name) !== 0) {
                    // saveUser finds the User by email, and updates the name
                    $personHelper->saveUser($real_name, (string) $existing->email);
                }
                $personHelper->saveProfileData($id, $profile);
                $this->setState('profile.id', $id);
                return true;
            }

            if ($email === '') {
                $app->enqueueMessage('An email address is required for a new profile', 'error');
                return false;
            }
            $conflicts = $personHelper->findUserIdentityConflicts($email, $real_name);
            $existingEmail = $conflicts['email'];
            $existingName = $conflicts['name'];
            if ($existingEmail && strcasecmp(trim((string) $existingEmail->name), $real_name) !== 0) {
                $app->enqueueMessage($real_name . '/' . $email . ' is invalid: email is already in use with name '
                        . $existingEmail->name, 'error');
                return false;
            }
            if (!$existingEmail && $existingName) {
                $app->enqueueMessage('Note: ' . $existingName->name . ' already exists with email '
                        . $existingName->email, 'warning');
            }

            // New Users must set their own password before logging in
            $user_id = $personHelper->saveUser($real_name, $email, 1, PersonHelper::USER_MODE_MANUAL);
            $personHelper->saveProfileData($user_id, $profile);
        } catch (\Throwable $exception) {
            $app->enqueueMessage($exception->getMessage(), 'error');
            return false;
        }

        $this->setState('profile.id', $user_id);
        if ($existingEmail) {
            $app->enqueueMessage('User ' . $real_name . ' was already registered: profile updated', 'info');
        } else {
            $app->enqueueMessage('Created user ' . $real_name . ' (preferred name ' . $profile['preferred_name'] . ')', 'info');
        }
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
                $db->setQuery('SELECT MAX(ordering) FROM #__ra_profiles');
                $max = $db->loadResult();
                $table->ordering = $max + 1;
            }
        }
    }

}
