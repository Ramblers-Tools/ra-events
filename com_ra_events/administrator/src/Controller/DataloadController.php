<?php

/**
 * @version    4.1.10
 * @package    com_ra_events
 * @author     Charlie Bigley <webmaster@bigley.me.uk>
 * @copyright  2025 Charlie Bigley
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 *
 * Processing to create the User records is done in the save function of the model
 *
 * 25/03/25 CB created from MailMan
 * 02/04/25 CB reinstate model->save (to actually copy the data file)
 * 07/04/25 CB use JPATH_ROOT for uploaded file
 * 10/04/25 CB validateUser to check username not already in use
 * 07/12/26 CB find / create users and profiles with com_ra_tools PersonHelper
 */

namespace Ramblers\Component\Ra_events\Administrator\Controller;

\defined('_JEXEC') or die;

use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Factory;
//use Joomla\CMS\Language\Multilanguage;
//use Joomla\CMS\Language\Text;
//use Joomla\CMS\MVC\Controller\AdminController;
use Joomla\CMS\MVC\Controller\FormController;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Ramblers\Component\Ra_events\Site\Helpers\BookingHelper;
use Ramblers\Component\Ra_tools\Site\Helpers\PersonHelper;
use Ramblers\Component\Ra_tools\Site\Helpers\ToolsHelper;

/**
 * Dataload controller class.
 *
 * @since  1.0.2
 */
class DataloadController extends FormController {

    protected $view_item = 'dataload';
// Ensure control returns to Dashboard, not dataloads
    protected $view_list = 'dashboard';
    // These four variables are passed as parameters by the calling program
    public $group_code;
    public $event_id;
    public $mode;
    public $filename;
    // These variables are used internally
    public $email;
    public $name;
    public $partner;
    public $user_id;
    protected $open;
    protected $toolsHelper;
    protected $error_count;
    protected $record_count;
    protected $bookings_created = 0;
    protected $bookings_required = 0;
    protected $users_created = 0;
    protected $users_required = 0;

//    public function __construct($config = array(), MVCFactoryInterface $factory = null, $app = null, $input = null) {
//        parent::__construct($config, $factory, $app, $input);
//        $this->db = Factory::getDbo();
//        $this->toolsHelper = new ToolsHelper;
//        $this->app = Factory::getApplication();
//        $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
//        $wa->registerAndUseStyle('ramblers', 'com_ra_tools/ramblers.css');
//    }

    public function cancel($key = null, $urlVar = null) {
        // Flush the data from the session..
        $this->app->setUserState('com_ra_events.edit.upload.data', null);
        $this->setRedirect('index.php?option=com_ra_tools&view=dashboard');
    }

    protected function parseLine($data) {
        /*
         * Sets up the internal fields this->group_code, this->name, this->email and this->partner
         * from a line of the file: group, name, email and (optionally) partner
         * Returns true if the line is valid
         */
        $this->group_code = strtoupper(trim((string) ($data[0] ?? '')));
        $this->name = trim((string) ($data[1] ?? ''));
        $this->email = strtolower(trim((string) ($data[2] ?? '')));
        $this->partner = trim((string) ($data[3] ?? ''));
        $errors = array();
        if ($this->group_code == '') {
            $errors[] = 'first column (Group code) is blank';
        }
        if ($this->name == '') {
            $errors[] = 'second column (name) is blank';
        }
        if ($this->email == '') {
            $errors[] = 'third column (email) is blank';
        } elseif (!filter_var($this->email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'email address ' . htmlspecialchars($this->email) . ' is not valid';
        }
        if (empty($errors)) {
            return true;
        }
        $this->error_count++;
        echo '<b>Line ' . $this->record_count . ': ' . implode(', ', $errors) . '</b><br>';
        return false;
    }

    public function processFile() {
        /*
         * This function is called twice:
         * The first time it is invoked from function save without a parameter,
         * so mode defaults to 1 - display mode
         *
         * After this, it invokes itself a second time passing parameter mode=2.
         * This carries out the actual updating of the database
         *
         * It needs two items of data: firstly the id of the event, secondly the
         * filename. Because these must be saved between two transactions they are stored in the user state.
         */
        // See if this is validation mode or processing mode
        $app = Factory::getApplication();
        $this->mode = $app->input->getInt('mode', '1');
        // Input details cannot be passed as parameters but are held in the state

        $this->event_id = $app->getUserState('com_ra_events.dataload.event_id', 0);
        if ($this->event_id == 0) {
            throw new \Exception("Can't find event number", 403);
        }
        $filename = $app->getUserState('com_ra_events.dataload.filename', '');
        if ($filename == '') {
            throw new \Exception("Can't find filename", 403);
        }
        $this->filename = JPATH_ROOT . '/images/com_ra_events/' . $filename;
        if (JDEBUG) {
            $diagnostic = "Event=$this->event_id, mode= $this->mode, filename= $this->filename";
            $app->enqueueMessage("Controller: " . $diagnostic, 'Message');
        }

        // Initialise variables.
        $back = 'administrator/index.php?option=com_ra_tools&view=dashboard';
        $this->record_count = 0;
        $this->error_count = 0;
        $this->users_required = 0;
        $this->users_created = 0;
        $wa = $app->getDocument()->getWebAssetManager();
        $wa->registerAndUseStyle('ramblers', 'com_ra_tools/ramblers.css');
        $toolsHelper = new ToolsHelper;

        $sql = "Select group_code, title from `#__ra_events` "
                . "WHERE id='" . $this->event_id . "'";
        $item = $toolsHelper->getItem($sql);

        $this->group_code = $item->group_code;
        $title = $item->group_code . ' ' . $item->title;

        if ($this->mode == 2) {
            echo '<h2>Processing ';
        } else {
            echo '<h2>Validating ';
        }
        echo 'CSV';

        echo '<h4>List=' . $title . '<br>File=';
        if (file_exists($this->filename)) {
            echo $filename . '</h4>';
        } else {
            echo $this->filename . ' not found</h4>';
            echo $toolsHelper->backButton($back);
            return false;
        }

//        if (substr(JPATH_ROOT, 14, 6) == 'joomla') {
//            echo '<h4>deleting test data</h4> ';
//            $this->purgeTestData();
//        }

        $response = $this->processRecords();
        echo '<br>' . $this->record_count . ' records read<br>';
        if ($this->error_count > 0) {
            echo "<b>$this->error_count errors</b><br>";
        }

        // Redirect as appropriate

        if ($this->mode == 1) {
            if ($this->users_required > 0) {
                echo $this->users_required . ' Users required<br>';
            }
            if ($this->bookings_required > 0) {
                echo $this->bookings_required . ' Bookings required<br>';
            }
            echo '<h4>If you continue, updates will be applied to the database.</h4>';
            $target = 'administrator/index.php?option=com_ra_events&view=dataload';
            echo $toolsHelper->buildButton($target, 'Cancel', False, 'granite');
            if (($this->bookings_required > 0 ) OR ($this->users_required > 0)) {
                $target = 'administrator/index.php?option=com_ra_events&task=dataload.processFile&mode=2';
                echo $toolsHelper->buildButton($target, 'Continue', False, 'red');
            }
        } else {
            if ($this->users_created > 0) {
                echo $this->users_created . ' Users created<br>';
            }
            if ($this->bookings_created > 0) {
                echo $this->bookings_created . ' Bookings created<br>';
            }
            // Flush the data from the session..
            $app->setUserState('com_ra_events.edit.upload.data', null);
            $app->setUserState('com_ra_events.dataload.event_id', null);
            $app->setUserState('com_ra_events.dataload.filename', null);

            echo $toolsHelper->backButton($back);
        }
    }

    protected function processRecords() {
        $bookingHelper = new BookingHelper;
        $personHelper = new PersonHelper;

        $this->record_count = 0;
        $handle = fopen($this->filename, "r");
        if ($handle === false) {
            echo 'Unable to open ' . $this->filename . '<br>';
            return false;
        }
        while (($data = fgetcsv($handle, 1000, ',', '"', '')) !== false) {
            $this->record_count++;
            if ($this->record_count == 1) {
                echo 'Ignoring header row<br>';
                continue;
            }
            if (substr(trim((string) $data[0]), 0, 1) == '#') {
                echo 'Ignoring comment ' . htmlspecialchars(implode(',', $data)) . '<br>';
                continue;
            }
            if (trim(implode('', $data)) == '') {
                continue;
            }
            if (!$this->parseLine($data)) {
                continue;
            }
            $name = htmlspecialchars($this->name);
            $email = htmlspecialchars($this->email);
            $booking_required = false;
            try {
                $user = $personHelper->findUserByEmail($this->email);
                if (is_null($user)) {
                    $this->users_required++;
                    $this->bookings_required++;
                    $message = 'User ' . $name . ' <b>not present</b> (' . $email . ')';
                    // Another user with the same name is not assumed to be the same person
                    $nameUser = $personHelper->findUserByName($this->name);
                    if (!is_null($nameUser)) {
                        $message .= ' - note that ' . htmlspecialchars($nameUser->name)
                                . ' already exists with email ' . htmlspecialchars($nameUser->email);
                    }
                    if ($this->mode == 2) {
                        $user_id = $personHelper->saveUser($this->name, $this->email, 0, PersonHelper::USER_MODE_IMPORT);
                        $personHelper->saveProfile($user_id, $this->name, $this->group_code);
                        $message .= ', User created';
                        if (JDEBUG) {
                            $message .= ', id=' . $user_id;
                        }
                        $this->users_created++;
                        $booking_required = true;
                    }
                } else {
                    $user_id = (int) $user->id;
                    $message = 'User ' . $name . ' exists for ' . $email;
                    if ((int) $user->block === 1) {
                        // Blocked users are never unblocked or booked by an import
                        $this->error_count++;
                        $message .= ', <b>blocked</b>: not booked';
                    } elseif ($bookingHelper->activeBookingId($this->event_id, $user_id) > 0) {
                        $message .= ', Booking <b>present</b>';
                    } else {
                        $message .= ', Booking <b>not present</b>';
                        $this->bookings_required++;
                        $booking_required = true;
                    }
                }

                if ($booking_required && $this->mode == 2) {
                    $booking_id = $bookingHelper->createBooking($this->event_id, $user_id, 1, $this->partner);
                    if ($booking_id === false) {
                        $this->error_count++;
                        $message .= ', <b>unable to create booking</b>';
                    } else {
                        $message .= ', <b>Booking created</b>';
                        $this->bookings_created++;
                    }
                }
            } catch (\Throwable $exception) {
                $this->error_count++;
                $message = 'User ' . $name . ' (' . $email . '): <b>error</b> ' . htmlspecialchars($exception->getMessage());
            }
            echo $message . '<br>';
        }
        fclose($handle);
        return true;
    }

    /**
     * Method to save data.
     *
     * @return  void
     *
     * @throws  Exception
     * @since   1.0.4
     */
    public function save($key = NULL, $urlVar = NULL) {
//        die('Controller save');
        // The actual processing of the data file is carried out in function process File
        // Check for request forgeries.
        $this->checkToken();

        // Initialise variables.
        $model = $this->getModel('Dataload', 'Administrator');

        // Get the user data.
        $app = Factory::getApplication();
        $data = $this->input->get('jform', array(), 'array');

        $files = $app->input->files->get('jform', array(), 'raw');
        $csv_file = $files['csv_file'];
        $filename = $csv_file['name'];

        // Validate the posted data.
        $data = $model->validate($form, $data);
        //       var_dump($filename);
        //       echo 'file is ' . $filename . '<br><br>';

        if ($filename == '') {
            $this->app->enqueueMessage('Please select the file', 'warning');
            $jform = $this->input->get('jform', array(), 'ARRAY');

            // Save the data in the session.
            $this->app->setUserState('com_ra_mailman.edit.upload.data', $jform);

            // Redirect back to the edit screen.
            $this->setRedirect(Route::_('/administrator/index.php?option=com_ra_mailman&view=dataload', false));
            $this->redirect();
        }
        // Save the data in the session.
        $this->app->setUserState('com_ra_mailman.edit.upload.data', $data);

        // Attempt to save the data.
        $return = $model->save($data);

        // Check for errors (lack of authority)
        if ($return === false) {
            // Redirect back to the edit screen.
            $this->setMessage('Save failed', $model->getError(), 'warning');
            $this->setRedirect(Route::_('index.php?option=com_ra_events&view=dataload&layout=edit', false));
            $this->redirect();
        }
//        echo 'Controller save 2<br>';
        $data = $this->input->get('jform', array(), 'array');
//        var_dump($data);
//        die;
        $this->app->setUserState('com_ra_events.dataload.event_id', $data['event']);
        $this->app->setUserState('com_ra_events.dataload.filename', $filename);
        $this->processFile();
    }

}
