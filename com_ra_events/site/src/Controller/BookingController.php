<?php

/**
 * 05/03/25 CB Created
 * 03/05/25 CB show counts
 * 26/07/25 CB add callback when editing
 * 06/08/24 CB show user_id if preferred name is not present
 * 09/09/25 CB deleted function notifyOrganiser
 * 01/10/25 CB accept bookings from email
 * 12/10/25 CB show provisional bookings in Summaries
 * 17/10/25 CB when making a booking from email, set callback
 * 05/11/25 CB comment out confirmBooking, does not seem to be used, prepare for booking_date
 * 11/11/25 CB special requests
 * 13/11/25 CB ignore blank special requests
 * 22/02/26 CB ensure user is logged in showBookings, disallow selection of users for past events
 *             resend confirmation email
 * 02/03/26 CB Commented out call to bookingHelper->createBooking
 * 16/06/26 CB correction for showBookings
 * 03/08/26 CB use ToolsHelper to decode token
 * 16/11/26 CB added amount_paid to booking table display
 * 29/11/26 CB cancel/confirm/resend/markPaid/markUnpaid: POST with token, organiser or editor only
 * 07/12/26 CB makeBooking / processEmail use BookingHelper decodeToken (com_ra_tools TokenHelper)
 * 09/12/26 RH removed Mark as paid/unpaid button and tasks: payments are recorded in com_ra_treasurer;
 *             Paid count and status use amount_paid
 * 09/12/26 RH action buttons stay on one row; Status column shows just the badge
 * 11/12/26 CB newBooking: the organiser or a Super User books someone else, chosen on the form;
 *             New Booking button at the top of showBookings
 * 11/12/26 CB makeBooking (without a token) and joinWaitlist: only your own booking, unless you are the organiser
 *             or a Super User (new booking) or may manage the event (existing booking)
 * 11/12/26 CB task unconfirmBooking (POST with token): Confirmed back to Provisional, emails the person
 *             booked; Make provisional icon on Confirmed rows of showBookings;
 *             showBooking only for the person booked or someone who may manage the event, shows amount paid
 * 11/12/26 CB selectUsers removed (superseded by New Booking); makeBooking comment updated
 * 17/12/26 RH New Booking button relabelled "Book someone else", as on the event page
 * 17/12/26 RH part payments: "Confirmed (Part paid)" on Show Bookings; paid places count only bookings paid in full
 * 22/12/26 RH showSummary(): answers to the event's questions quoted in the SQL
 */

namespace Ramblers\Component\Ra_events\Site\Controller;

\defined('_JEXEC') or die;

//use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Factory;
use \Joomla\CMS\Helper\ContentHelper;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\MVC\Controller\FormController;
use Joomla\CMS\Table\Table;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Ramblers\Component\Ra_events\Site\Helpers\BookingHelper;
use Ramblers\Component\Ra_events\Site\Helpers\EventsHelper;
use Ramblers\Component\Ra_events\Site\Helpers\IceHelper;
use Ramblers\Component\Ra_tools\Site\Helpers\SchemaHelper;
use Ramblers\Component\Ra_tools\Site\Helpers\ToolsHelper;
use Ramblers\Component\Ra_tools\Site\Helpers\ToolsTable;

/**
 * Booking class.
 *
 * @since  4.1.0
 */
class BookingController extends FormController {

    protected $app;
    protected $current_user_id;
    protected $id;
    protected $table;
    protected $toolsHelper;
    protected $bookingHelper;

//    protected $params;

    public function __construct() {
        parent::__construct();
        $this->app = Factory::getApplication();
        $this->id = $this->app->input->getInt('id', '0');
        $this->current_user_id = Factory::getApplication()->getSession()->get('user')->id;
        $this->table = Factory::getApplication()->bootComponent('com_ra_events')->getMVCFactory()->createTable('Bookings', 'Administrator');
        if ($this->id > 0) {
            $this->table->load($this->id);
        }
        $this->toolsHelper = new ToolsHelper;
        $this->bookingHelper = new BookingHelper;
        $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
        $wa->registerAndUseStyle('ramblers', 'com_ra_tools/ramblers.css');
    }

    public function cancelBooking() {
        $this->checkToken('post');
        $booking = $this->bookingHelper->requireManageBooking($this->input->post->getInt('id', 0));
        $this->bookingHelper->cancelBooking($booking->id, $booking->user_id);
        $this->returnToBookings($booking->event_id);
    }

    /**
     * Make provisional icon on the list of bookings: a Confirmed booking back to Provisional
     */
    public function unconfirmBooking() {
        $this->checkToken('post');
        $booking = $this->bookingHelper->requireManageBooking($this->input->post->getInt('id', 0));
        if ((int) $booking->state === 1) {
            $this->bookingHelper->unconfirmBooking($booking->id);
            $this->app->enqueueMessage('Booking changed to Provisional', 'message');
        } else {
            $this->app->enqueueMessage('Only a Confirmed booking can be made Provisional', 'warning');
        }
        $this->returnToBookings($booking->event_id);
    }

    public function confirmBooking() {
        $this->checkToken('post');
        $booking = $this->bookingHelper->requireManageBooking($this->input->post->getInt('id', 0));
        $this->bookingHelper->confirmBooking($booking->id);
        $this->returnToBookings($booking->event_id);
    }

    public function joinWaitlist() {
        if (Factory::getApplication()->getIdentity()->id == 0) {
            throw new \Exception('You must be logged on to join the waiting list', 403);
        }
        $menu_id = $this->app->input->getInt('Itemid', '0');
        $event_id = $this->app->input->getInt('event_id', '0');
        $user_id = $this->app->input->getInt('user_id', '0');
        // Same rules as a new booking: yourself, or someone else if organiser or Super User
        $new = 0;
        $this->checkMakeBookingAccess($new, $event_id, $user_id);
        $id = $this->lookupBooking($event_id, $user_id);

        $this->app->setUserState('com_ra_events.bookingform.id', $id);
        $this->app->setUserState('com_ra_events.bookingform.event_id', $event_id);
        $this->app->setUserState('com_ra_events.bookingform.user_id', $user_id);
        $this->app->setUserState('com_ra_events.bookingform.callback', '');
        $this->app->setUserState('com_ra_events.bookingform.waitlist', 1);
        $this->app->setUserState('com_ra_events.bookingform.select_user', 0);

        $target = 'index.php?option=com_ra_events&view=bookingform&Itemid=' . $menu_id;
        $target .= '&event_id=' . $event_id . '&id=' . $id;
        $this->setRedirect(Route::_($target, false));
        $this->redirect();
    }

    /**
     * Redirect back to the list of bookings for the event (Itemid as posted)
     */
    private function returnToBookings($event_id) {
        $target = 'index.php?option=com_ra_events&task=booking.showBookings&event_id=';
        $target .= (int) $event_id . '&Itemid=' . $this->input->getInt('Itemid', 0);
        $this->setRedirect(Route::_($target, false));
        $this->redirect();
    }

    public function createBooking() {
// invoked from tmpl/event/book
        $current_userid = Factory::getApplication()->getSession()->get('user')->id;
        if ($current_userid == 0) {
            throw new \Exception('You must be logged in to make a booking', 403);
        }
        $event_id = $this->app->input->getInt('event_id', '0');
        $user_id = $this->app->input->getInt('user_id', '0');
        $menu_id = $this->app->input->getInt('Itemid', '0');
// Validate input
        $sql = 'SELECT bookable, contact_id FROM #__ra_events WHERE id=' . $event_id;
        $item = $this->toolsHelper->getItem($sql);
        if ($item->bookable == 0) {
            throw new \Exception('This event cannot be booked', 403);
        }
// Commented out 02/03/26
//        $booking_id = $this->bookingHelper->createBooking($event_id, $user_id);
//        $this->bookingHelper->confirmBooking($booking_id);
// redirect to display form
        $target = 'index.php?option=com_ra_events&view=event&id=' . $event_id . '&Itemid=' . $menu_id;
        $this->redirect($target);
    }

    private function lookupBooking($event_id, $user_id) {
        $sql = 'SELECT id FROM #__ra_bookings WHERE event_id=' . $event_id;
        $sql .= ' AND user_id=' . $user_id;
        $sql .= ' AND state != -2';
        $id = $this->toolsHelper->getValue($sql);
        if (is_null($id)) {
            return 0;
        } else {
            return $id;
        }
    }

    /**
     * makeBooking without a token takes the booking, event and user from the link, so check
     * the current user may act on them. An existing booking: your own, or one on an event you
     * may manage (as for the Edit button on the list of bookings). A new booking: for yourself,
     * or for someone else if you are the organiser or a Super User (as for New Booking).
     * The event and user are taken from the existing booking, not from the link.
     */
    private function checkMakeBookingAccess(&$id, &$event_id, &$user_id) {
        $current = (int) $this->current_user_id;
        if ($id > 0) {
            $sql = 'SELECT event_id, user_id FROM #__ra_bookings WHERE id=' . (int) $id;
            $booking = $this->toolsHelper->getItem($sql);
            if (is_null($booking)) {
                throw new \Exception('Booking not found', 404);
            }
            if ((int) $booking->user_id !== $current && !$this->bookingHelper->canManageEvent($booking->event_id)) {
                throw new \Exception('You can only change your own booking', 403);
            }
            $event_id = (int) $booking->event_id;
            $user_id = (int) $booking->user_id;
            return;
        }
        if ($user_id == 0) {
            $user_id = $current;
        }
        if ((int) $user_id !== $current && !$this->bookingHelper->canBookForOthers($event_id)) {
            throw new \Exception('Only the organiser can make bookings for other people', 403);
        }
    }

    public function makeBooking() {
        /*
         * This is invoked from three places:
         * From processEmail (following a link embedded into an email)]
         * From the display of a single booking (via BookingHelper->showBookings)
         * From the display of existing bookings (task=booking.showBookings)
         */
        $menu_id = $this->app->input->getInt('Itemid', '0');
        $token = $this->app->input->getCmd('token', '');
        if ($token == '') {
            if (Factory::getApplication()->getIdentity()->id == 0) {
                throw new \Exception('You must be logged on to make or edit a booking', 403);
            }
            $id = $this->app->input->getInt('id', '0');
            $event_id = $this->app->input->getInt('event_id', '0');
            $user_id = $this->app->input->getInt('user_id', '0');
            $callback = $this->app->input->getWord('callback', '');
            $this->checkMakeBookingAccess($id, $event_id, $user_id);
        } else {
            $bookingHelper = new BookingHelper;
            $details = $bookingHelper->decodeToken($token);
            if ($details === false) {
                Factory::getApplication()->enqueueMessage('Sorry, this booking link is not valid. Please log in to the website to book', 'error');
                $this->setRedirect('index.php');
                return false;
            }
            $user_id = $details->user_id;
            $event_id = $details->event_id;
            $message = 'makeBooking: event=' . $event_id . ', user=' . $user_id;
            // Check booking does not already exist
            $id = $this->lookupBooking($event_id, $user_id);
            if ($id > 0) {
                $message .= 'You are already booked onto this Event';
                Factory::getApplication()->enqueueMessage($message, 'warning');
                return false;
            }
//            echo "event_id=$event_id<br>";
//            echo "user_id=$user_id<br>";
//            echo "date=$date<br>";
//            echo "mode=$mode<br>";
            $id = $this->lookupBooking($event_id, $user_id);
            $message .= ', id=' . $id;
            if (JDEBUG) {
                Factory::getApplication()->enqueueMessage($message, 'info');
            }   
            $callback = 'email';
        }
//        Factory::getApplication()->enqueueMessage('id=' . $id, 'info');
// event_id cannot be passed to the view directly, so it is stored in the State
        $this->app->setUserState('com_ra_events.bookingform.id', $id);
        $this->app->setUserState('com_ra_events.bookingform.event_id', $event_id);
        $this->app->setUserState('com_ra_events.bookingform.user_id', $user_id);
        $this->app->setUserState('com_ra_events.bookingform.callback', $callback);
        $this->app->setUserState('com_ra_events.bookingform.select_user', 0);

// redirect to edit form
        $target = 'index.php?option=com_ra_events&view=bookingform&Itemid=' . $menu_id;
        $target .= '&event_id=' . $event_id . '&id=' . $id . '&token=' . $token;
        $this->setRedirect(Route::_($target, false));
        $this->redirect();
    }

    /**
     * New Booking button (event page and list of bookings): the organiser or a Super User
     * books someone else onto the event, choosing the person on the booking form
     */
    public function newBooking() {
        if ($this->current_user_id == 0) {
            throw new \Exception('You must be logged on to make a booking', 403);
        }
        $event_id = $this->app->input->getInt('event_id', 0);
        $menu_id = $this->app->input->getInt('Itemid', 0);
        $callback = $this->app->input->getWord('callback', '');
        if (!$this->bookingHelper->canBookForOthers($event_id)) {
            throw new \Exception('Only the organiser can make bookings for other people', 403);
        }
        $sql = 'SELECT bookable, state, event_date FROM #__ra_events WHERE id=' . $event_id;
        $event = $this->toolsHelper->getItem($sql);
        if (is_null($event) || $event->bookable == 0 || $event->state != 1
                || new \DateTime($event->event_date) < new \DateTime('today')) {
            throw new \Exception('This event is not open for bookings', 403);
        }

// event_id cannot be passed to the view directly, so it is stored in the State
        $this->app->setUserState('com_ra_events.bookingform.id', 0);
        $this->app->setUserState('com_ra_events.edit.booking.id', 0);
        $this->app->setUserState('com_ra_events.edit.booking.data', null);
        $this->app->setUserState('com_ra_events.bookingform.event_id', $event_id);
        $this->app->setUserState('com_ra_events.bookingform.user_id', 0);
        $this->app->setUserState('com_ra_events.bookingform.callback', $callback === 'showBookings' ? 'showBookings' : '');
        $this->app->setUserState('com_ra_events.bookingform.waitlist', 0);
        $this->app->setUserState('com_ra_events.bookingform.select_user', 1);

        $target = 'index.php?option=com_ra_events&view=bookingform&Itemid=' . $menu_id;
        $target .= '&event_id=' . $event_id . '&id=0';
        $this->setRedirect(Route::_($target, false));
        $this->redirect();
    }

    public function processEmail() {
        /*
         * This will be invoked by the user clicking on a link from an email
         * they have been sent by a batch job containing a token
         *
         */
        $objApp = Factory::getApplication();
        $token = $objApp->input->getCmd('token', '');
        $bookingHelper = new BookingHelper;
        $details = $bookingHelper->decodeToken($token);
        if ($details === false) {
            $message = 'Sorry, this booking link is not valid. Please log in to the website to book';
            Factory::getApplication()->enqueueMessage($message, 'error');
            $this->setRedirect('index.php');
            return;
        }
        $user_id = $details->user_id;
        $event_id = $details->event_id;

// Check that the Event is still valid
        $sql = 'SELECT e.id, e.title, e.state, ';
        $sql .= 'DATEDIFF(CURRENT_DATE,e.event_date) as days_to_go, ';
        $sql .= 'publication_date, DATEDIFF(e.publication_date,CURRENT_DATE) as publish_to_go ';
        $sql .= 'FROM #__ra_events AS e ';
        $sql .= 'WHERE e.id=' . $event_id;
        $item = $this->toolsHelper->getItem($sql);
        if (is_null($item)) {
            $message = 'Event ' . $event_id . ' not found';
            Factory::getApplication()->enqueueMessage($message, 'error');
            $this->setRedirect('index.php');
            return;
        }
        if ($item->days_to_go > 0) {
            $message = 'Event ' . $item->title . ' was ' . $item->days_to_go . ' days ago';
            Factory::getApplication()->enqueueMessage($message, 'error');
            $this->setRedirect('index.php');
            return;
        }
// Check that the Publication date has been reached
        if ($item->publish_to_go > 0) {
            $message = 'Event ' . $item->title . ': Booking not accepted until ' . HTMLHelper::_('date', $item->publication_date, 'd M y');
            $message .= ' (' . $item->publish_to_go . ' days to go)';
            Factory::getApplication()->enqueueMessage($message, 'error');
            $this->setRedirect('index.php');
            return;
        }
        if ($item->state < 1) {
            $message = 'Event ' . $item->title . ' is no longer valid: state= ' . $item->state;
            Factory::getApplication()->enqueueMessage($message, 'error');
            $this->setRedirect('index.php');
            return;
        }
// Check that the User is still valid
        $sql = 'SELECT u.name, u.block, p.preferred_name ';
        $sql .= 'FROM #__users AS u ';
        $sql .= 'LEFT JOIN #__ra_profiles AS p ON p.id = u.id ';
        $sql .= 'WHERE u.id=' . $user_id;
        $user = $this->toolsHelper->getItem($sql);
        if (is_null($user)) {
            $message = 'User ' . $user_id . ' not found';
            Factory::getApplication()->enqueueMessage($message, 'error');
            $this->setRedirect('index.php');
            return;
        }
        if (is_null($user->preferred_name)) {
            $message = 'Preferred name not found for ' . $user->name . ' (' . $user_id . ')';
            Factory::getApplication()->enqueueMessage($message, 'error');
            $this->setRedirect('index.php');
            return;
        }
        if ($user->block == 1) {
            $message = 'Sorry ' . $user->preferred_name . ', you  have been blocked from logging on. ';
            $message .= 'Please contact the membership secretary.';
            Factory::getApplication()->enqueueMessage($message, 'error');
            $this->setRedirect('index.php');
            return;
        }
        $id = $this->lookupBooking($event_id, $user_id);
        if ($id > 0) {
            $message .= 'You are already booked onto this Event';
            Factory::getApplication()->enqueueMessage($message, 'warning');
            $target = 'index.php?option=com_ra_events&task=booking.showBooking&id=' . $id;
        } else {
            $target = 'index.php?option=com_ra_events&task=booking.makeBooking&token=' . $token;
            $target .= '&event_id=' . $event_id;
            $target .= '&callback=email';
        }
//        die($token . ' ' . $event_id . ' ' . $user_id . ' ' . $target);
        $this->setRedirect($target);
    }

    public function resendConfirmation() {
        $this->checkToken('post');
        $booking = $this->bookingHelper->requireManageBooking($this->input->post->getInt('id', 0));
        $this->bookingHelper->sendAcknowledgement($booking->id, 1);
        Factory::getApplication()->enqueueMessage('Confirmation resent', 'info');
        $this->returnToBookings($booking->event_id);
    }

    public function showBooking() {
        $booking_id = $this->app->input->getInt('id', '0');
        if ($this->current_user_id == 0) {
            // Usually reached from a link in an email: log in, then come back here
            $return = urlencode(base64_encode(Uri::getInstance()->toString()));
            $this->app->enqueueMessage('Please log in to see this booking', 'warning');
            $this->setRedirect(Route::_('index.php?option=com_users&view=login&return=' . $return, false));
            $this->redirect();
        }
        $bookingHelper = new BookingHelper;
        $sql = 'SELECT b.event_id, b.user_id, b.state, b.amount_paid, p.preferred_name ';
        $sql .= 'FROM #__ra_bookings AS b ';
        $sql .= 'INNER JOIN #__ra_events AS e ON e.id = b.event_id ';
        $sql .= 'LEFT JOIN #__contact_details AS c ON c.id = e.contact_id ';
        $sql .= 'LEFT JOIN #__ra_profiles AS p ON p.id = b.user_id ';
        $sql .= 'WHERE b.id=' . $booking_id;
        $item = $this->toolsHelper->getItem($sql);
        if (is_null($item)) {
            echo 'No details found for booking ' . $booking_id . '<br>';
        } elseif (!$bookingHelper->canViewBooking($item->user_id, $item->event_id)) {
            throw new \Exception('You are not authorised to see this booking', 403);
        } else {
            if ((int) $item->user_id === (int) $this->current_user_id) {
                echo 'Hi ' . $item->preferred_name . '<br>';
            } else {
                echo '<h3>Booking for ' . htmlspecialchars((string) $item->preferred_name, ENT_QUOTES, 'UTF-8') . '</h3>';
            }
            echo $bookingHelper->getBookingDetails($booking_id);
            // Recorded in RA Treasurer: blank if nothing recorded; zero means paid then refunded
            $paid = BookingHelper::money($item->amount_paid);
            echo 'Amount paid: <b>' . $paid . '</b><br>';
            $target = 'index.php?option=com_ra_events&view=event&id=' . $item->event_id;
            echo $this->toolsHelper->buildButton($target, 'Show Event',false,'grey') ;
        }

        $target = 'index.php?option=com_ra_events&view=events';
        echo $this->toolsHelper->buildButton($target, 'Show All Events',false,'teal') ;
    }

    public function showBookings() {
        // Check User is logged in
        if ($this->current_user_id == 0) {
            $message = 'You must be logged in to view bookings';
            Factory::getApplication()->enqueueMessage($message, 'warning');
            $this->setRedirect('index.php');
            $this->redirect();
            return;
        }        
                
        $event_id = $this->app->input->getInt('event_id', '0');
        $menu_id = $this->app->input->getInt('Itemid', '0');
        $print = $this->app->input->getWord('print', 'N');
// Set up callback so after editing a booking, control passes back to here
        $this->app->setUserState('com_ra_events.event.callback', 'showBookings');
        $sql = 'SELECT e.id, e.title, e.booking1, e.booking2, e.event_date, e.requires_payment, e.fee_per_place, e.max_bookings, e.requires_ice, c.user_id, ';
        $sql .= 'e.bookable, e.state AS event_state ';
        $sql .= 'FROM #__ra_events AS e ';
        $sql .= 'INNER JOIN #__contact_details AS c ON c.id = e.contact_id ';
        $sql .= 'WHERE e.id=' . $event_id;
        $item = $this->toolsHelper->getItem($sql);
        $title = $item->title;

        // Check if event is in the future
        $event_date = new \DateTime($item->event_date);
        $today = new \DateTime('today');
        $is_future_event = ($event_date >= $today);
        echo '<h2>Bookings for ' . $title . '</h2>';
        if ($print == 'N' && $is_future_event && $item->bookable == 1 && $item->event_state == 1
                && $this->bookingHelper->canBookForOthers($event_id)) {
            $target_new = 'index.php?option=com_ra_events&task=booking.newBooking&event_id=' . $event_id;
            $target_new .= '&callback=showBookings&Itemid=' . $menu_id;
            echo '<div class="ra-event-actions">' . $this->toolsHelper->buildButton($target_new, 'Book someone else', false, 'darkgreen') . '</div>';
        }

        $canEdit = false;
        if ($print == 'N') {
            $canDo = ContentHelper::getActions('com_ra_events');
            if ($canDo->get('core.edit')) {
                $canEdit = true;
            } else {
                $current_user = Factory::getApplication()->getSession()->get('user')->id;
                if ($item->user_id == $current_user) {
                    $canEdit = true;
                }
            }
        }
//        if ($current->user->id !== $this->item->contact_id) {
//            throw new \Exception('This function only available to the event organiser', 403);
//        }
        $target_email = 'index.php?option=com_ra_tools&task=system.eventAttendees&id=';

        $table = new ToolsTable;
        $header = 'Status, Name, Places, Guest ';
        if ($item->booking1 !== '') {
            $header .= ',' . $item->booking1;
        }
        if ($item->booking2 !== '') {
            $header .= ',' . $item->booking2;
        }
        $header .= ', Booked,Paid';
        // Emergency contacts are only for the organiser - this page is visible to any
        // logged-in member, so the event flag alone is not enough to gate them.
        $showIce = ($item->requires_ice == 1) && $canEdit;
        if ($showIce) {
            $header .= ', ICE';
        }
        if ($canEdit) {
            $header .= ', Action';
        }
        $table->add_header($header);

        $sql = 'SELECT DISTINCT b.*, ';
        $sql .= 'p.preferred_name, s.title ';
        $sql .= 'FROM #__ra_bookings AS b ';
        $sql .= 'INNER JOIN #__ra_profiles AS p ON p.id = b.user_id  ';
        $sql .= 'INNER JOIN #__users AS u ON u.id = b.user_id  ';
        $sql .= 'INNER JOIN #__ra_event_states AS s ON s.id = b.state  ';
        $sql .= 'WHERE b.event_id=' . $event_id;
        $sql .= ' AND b.state != -1';
        $sql .= ' AND b.state != -2';
        $sql .= ' ORDER BY s.seq, p.preferred_name';

        $target_edit = 'index.php?option=com_ra_events&task=booking.makeBooking&Itemid=' . $menu_id;
        $target_edit .= '&callback=showBookings';
        $rows = $this->toolsHelper->getRows($sql);
        $bookingHelper = new BookingHelper;
        $guestsByBooking = $bookingHelper->guestNamesForEvent($event_id);
        $guestModals = '';
        $iceModals = '';
        $iceByUser = array();
        if ($showIce) {
            $iceHelper = new IceHelper;
            $iceByUser = $iceHelper->getForEvent($event_id);
        }
        $provisional_bookings = 0;
        $provisional_places = 0;
        $confirmed_bookings = 0;
        $confirmed_places = 0;
        $paid_bookings = 0;
        $paid_places = 0;
        foreach ($rows as $row) {
            if ($row->state == 0) {
                $provisional_bookings++;
                $provisional_places = $provisional_places + $row->num_places;
            } elseif ($row->state == 1) {
                $confirmed_bookings++;
                $confirmed_places = $confirmed_places + $row->num_places;
                if ($item->requires_payment && BookingHelper::isFullyPaid($row->amount_paid, BookingHelper::amountDueFor($item->fee_per_place, $row->num_places))) {
                    $paid_bookings++;
                    $paid_places = $paid_places + $row->num_places;
                }
            }
//$table->add_item($row->title);
            $table->add_item(BookingHelper::showState($row->state, $row->amount_paid, $item->requires_payment, true,
                            BookingHelper::amountDueFor($item->fee_per_place, $row->num_places)));
            if ($row->preferred_name == '') {
                $table->add_item('<b>User ' . $row->user_id . '</b>');
                $message = 'Please check Backend>RA Dashboard>MailMan Reports>Contacts Report for user ' . $row->user_id;
                $this->app->enqueueMessage($message, 'warning');
            } else {
                $target = $target_email . $event_id . '&booking_id=' . $row->id;
                $class = '<span class="icon-envelope" aria-hidden="true"></span>';
                $link = $this->toolsHelper->buildLink($target, $class, false);
                $table->add_item($row->preferred_name . $link);
            }
            $table->add_item($row->num_places);
            if (!empty($guestsByBooking[$row->id])) {
                $modalId = 'guestsModal' . $row->id;
                $q = chr(34);
                $guestButton = '<a class=' . $q . 'ra-icon-btn ra-dark' . $q;
                $guestButton .= ' href=' . $q . '#' . $modalId . $q;
                $guestButton .= ' title=' . $q . 'Show guests' . $q;
                $guestButton .= ' data-bs-toggle=' . $q . 'modal' . $q;
                $guestButton .= ' target=' . $q . '_self' . $q . '>';
                $guestButton .= '<span class="icon-users" aria-hidden="true"></span></a>';
                $table->add_item($guestButton);

                $guestList = '<ul>';
                foreach ($guestsByBooking[$row->id] as $guestName) {
                    $guestList .= '<li>' . htmlspecialchars($guestName) . '</li>';
                }
                $guestList .= '</ul>';
                $guestModals .= HTMLHelper::_(
                        'bootstrap.renderModal',
                        $modalId,
                        array(
                            'title' => 'Guests for ' . $row->preferred_name,
                            'height' => '50%',
                            'width' => '20%',
                            'modalWidth' => '50',
                            'bodyHeight' => '100',
                            'footer' => '<button class="btn btn-outline-primary" data-bs-dismiss="modal">Close</button>'
                        ),
                        $guestList
                );
            } else {
                $table->add_item($row->partner);
            }
            if ($item->booking1 !== '') {
                $table->add_item($row->custom1);
            }
            if ($item->booking2 !== '') {
                $table->add_item($row->custom2);
            }

            $table->add_item(HTMLHelper::_('date', $row->created, 'd M y H:i'));
             $table->add_item(BookingHelper::money($row->amount_paid));
            if ($showIce) {
                $ice = isset($iceByUser[$row->user_id]) ? $iceByUser[$row->user_id] : null;
                if (is_null($ice)) {
                    $table->add_item('<i>Not supplied</i>');
                } else {
                    $modalId = 'iceModal' . $row->id;
                    $q = chr(34);
                    $iceButton = '<a class=' . $q . 'ra-icon-btn ra-red' . $q;
                    $iceButton .= ' href=' . $q . '#' . $modalId . $q;
                    $iceButton .= ' title=' . $q . 'Emergency contact' . $q;
                    $iceButton .= ' data-bs-toggle=' . $q . 'modal' . $q;
                    $iceButton .= ' target=' . $q . '_self' . $q . '>';
                    $iceButton .= '<span class="icon-phone" aria-hidden="true"></span></a>';
                    $table->add_item($iceButton);

                    $iceBody = '<ul>';
                    $iceBody .= '<li><b>Contact:</b> ' . htmlspecialchars($ice->contact_name) . '</li>';
                    $iceBody .= '<li><b>Relationship:</b> ' . htmlspecialchars($ice->relationship) . '</li>';
                    $iceBody .= '<li><b>Telephone:</b> ' . htmlspecialchars($ice->phone) . '</li>';
                    $iceBody .= '</ul>';
                    $iceModals .= HTMLHelper::_(
                            'bootstrap.renderModal',
                            $modalId,
                            array(
                                'title' => 'Emergency contact for ' . $row->preferred_name,
                                'height' => '50%',
                                'width' => '20%',
                                'modalWidth' => '50',
                                'bodyHeight' => '100',
                                'footer' => '<button class="btn btn-outline-primary" data-bs-dismiss="modal">Close</button>'
                            ),
                            $iceBody
                    );
                }
            }
            if ($canEdit) {
                $target = $target_edit . '&event_id=' . $row->event_id . '&user_id=' . $row->user_id;
                $target .= '&id=' . $row->id;
                $actions = $this->iconButton($target, 'icon-pencil-2', 'Edit booking', 'ra-dark');
                $post = ['id' => $row->id, 'Itemid' => $menu_id];
                if ($row->state == 0) {
                    $actions .= $this->bookingHelper->iconTaskButton('booking.resendConfirmation', $post, 'icon-envelope', 'Resend acknowledgement', 'ra-orange');
                    $actions .= $this->bookingHelper->iconTaskButton('booking.confirmBooking', $post, 'icon-ok', 'Confirm booking', 'ra-green');
                } elseif ($row->state == 1) {
                    $actions .= $this->bookingHelper->iconTaskButton('booking.resendConfirmation', $post, 'icon-envelope', 'Resend confirmation', 'ra-orange');
                    $actions .= $this->bookingHelper->iconTaskButton('booking.unconfirmBooking', $post, 'icon-undo', 'Make provisional', 'ra-dark',
                            'Change this booking back to Provisional? The person booked will be told by email.');
                }
                if ($row->state == 0 || $row->state == 1 || $row->state == -1) {
                    $actions .= $this->bookingHelper->iconTaskButton('booking.cancelBooking', $post, 'icon-trash', 'Cancel booking', 'ra-red', 'Are you sure you want to cancel this booking?');
                }
                $table->add_item(BookingHelper::actionsRow($actions));
            }
            $table->generate_line();
        }
        $table->generate_table();
        echo $guestModals;
        echo $iceModals;
        echo '<div class="ra-stat-tiles">';
        echo $this->statTile('icon-calendar', 'Provisional', $provisional_bookings . ' bookings, ' . $provisional_places . ' places', 'ra-orange');
        echo $this->statTile('icon-users', 'Confirmed', $confirmed_bookings . ' bookings, ' . $confirmed_places . ' places', 'ra-green');
        if ($item->requires_payment) {
            echo $this->statTile('icon-cart', 'Paid', $paid_bookings . ' bookings, ' . $paid_places . ' places', 'ra-teal');
        }
        echo $this->statTile('icon-user', 'Max Places', $item->max_bookings, 'ra-grey');
        echo '</div>';
// Show any special requests
        $sql = 'SELECT b.special_request, p.preferred_name ';
        $sql .= 'FROM #__ra_bookings as b ';
        $sql .= 'INNER JOIN #__ra_profiles AS p  ON p.id = b.user_id';
        $sql .= ' WHERE (special_request IS NOT NULL) ';
        $sql .= ' AND NOT (special_request = "") ';
        $sql .= 'AND b.event_id=' . $event_id;
        $sql .= ' ORDER BY special_request, p.preferred_name';
        $rows = $this->toolsHelper->getRows($sql);
        if ($rows) {
            echo '<h4>Special requests</h4>';
            $header = 'Request,Name';
            $table = new ToolsTable;
            $table->add_header($header);
            foreach ($rows as $row) {
                $table->add_item($row->special_request);
                $table->add_item($row->preferred_name);

                $table->generate_line();
            }
            $table->generate_table();
        } else {
            echo 'No special requests<br>';
        }
// Show the waiting list
        $sql = 'SELECT b.id, b.user_id, b.created, b.num_places, p.preferred_name ';
        $sql .= 'FROM #__ra_bookings AS b ';
        $sql .= 'INNER JOIN #__ra_profiles AS p ON p.id = b.user_id ';
        $sql .= 'WHERE b.event_id=' . $event_id;
        $sql .= ' AND b.state=-1';
        $sql .= ' ORDER BY b.created';
        $rows = $this->toolsHelper->getRows($sql);
        echo '<h4>Waiting List</h4>';
        if ($rows) {
            $header = 'Name,Joined,Places';
            if ($canEdit) {
                $header .= ',Action';
            }
            $table = new ToolsTable;
            $table->add_header($header);
            foreach ($rows as $row) {
                $table->add_item($row->preferred_name);
                $table->add_item(HTMLHelper::_('date', $row->created, 'd M y H:i'));
                $table->add_item($row->num_places);
                if ($canEdit) {
                    $actions = $this->bookingHelper->waitlistButtons($row, $menu_id,
                            ($confirmed_places + $provisional_places + $row->num_places) > $item->max_bookings);
                    $table->add_item(BookingHelper::actionsRow($actions));
                }
                $table->generate_line();
            }
            $table->generate_table();
        } else {
            echo 'No one on the waiting list<br>';
        }
        // Show summaries of custom fields
        if ($item->booking1 !== '') {
            $this->showSummary($item->id, 1, $item->booking1);
            echo '<br>';
        }
        if ($item->booking2 !== '') {
            $this->showSummary($item->id, 2, $item->booking2);
            echo '<br>';
        }

        $back = 'index.php?option=com_ra_events&view=event&id=' . $event_id;
        $back .= '&Itemid=' . $menu_id;
        echo $this->toolsHelper->backButton($back);
    }

    private function iconButton($url, $icon, $title, $colour, $confirmMessage = '') {
        $q = chr(34);
        $out = '<a class=' . $q . 'ra-icon-btn ' . $colour . $q;
        $out .= ' href=' . $q . $url . $q;
        $out .= ' title=' . $q . $title . $q;
        if ($confirmMessage !== '') {
            $out .= ' onclick=' . $q . 'return confirm(' . "'" . $confirmMessage . "'" . ');' . $q;
        }
        $out .= ' target=' . $q . '_self' . $q . '>';
        $out .= '<span class="' . $icon . '" aria-hidden="true"></span></a>';
        return $out;
    }

    private function statTile($icon, $title, $body, $colour) {
        $out = '<div class="ra-stat-tile ' . $colour . '">';
        $out .= '<span class="ra-stat-icon ' . $icon . '" aria-hidden="true"></span>';
        $out .= '<span><span class="ra-stat-title">' . $title . '</span>' . $body . '</span>';
        $out .= '</div>';
        return $out;
    }

    private function showSummary($id, $num, $field) {
        echo "<b>Summary for $field</b><br>";
        $sql1 = 'SELECT `custom' . $num . '` AS `value`, COUNT(id) AS `count`, ';
        $sql1 .= 'SUM(num_places) AS `nr` ';
        $sql1 .= 'FROM #__ra_bookings ';
        $sql1 .= 'WHERE event_id=' . $id . '  ';
        $sql_where = 'AND state in (0,1) ';
        $sql2 = 'GROUP BY `custom' . $num . '` ';
        $sql2 .= 'ORDER BY `custom' . $num . '` ';
        $rows = $this->toolsHelper->getRows($sql1 . $sql_where . $sql2);
//        $report .= $sql;
        $table = new ToolsTable;
        $header = 'Value,All bookings,All places,Confirmed bookings, Confirmed places,Provisional bookings, Provisional places ';
        $table->add_header($header);
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        foreach ($rows as $row) {
            $table->add_item($row->value);

            $table->add_item($row->count);
            $table->add_item($row->nr);

            $sql_where = 'AND state=1 AND `custom' . $num . '` =' . $db->quote((string) $row->value) . ' ';
            $item = $this->toolsHelper->getItem($sql1 . $sql_where . $sql2);
            $table->add_item($item->count);
            $table->add_item($item->nr);

            $sql_where = 'AND state=0 AND `custom' . $num . '` =' . $db->quote((string) $row->value) . ' ';
            $item = $this->toolsHelper->getItem($sql1 . $sql_where . $sql2);
            $table->add_item($item->count);
            $table->add_item($item->nr);

            $table->generate_line();
        }
        $table->generate_table();
    }

    public function test() { // 127.0.0.0/index.php?option=com_ra_events&task=booking.test
        echo 'Test<br>';

        $helper = new BookingHelper;
        $helper->notifyOrganiser(2);
        return;
// event 64 = website training
        $token = $helper->encodeToken(64, 935, 1);  // event_id, user_id, mode
        $target = 'index.php?option=com_ra_events&task=booking.processEmail&token=' . $token;
        $this->setRedirect(Route::_($target, false));
        return;

        echo "test: token is $token<br>";
        $details = $helper->decodeToken($token);
        var_dump($details);
        //      return;
        echo "Generating invitation<br>";
        echo $helper->generateInvitation('', 63, 979);
//        $table = Factory::getApplication()->bootComponent('com_ra_events')->getMVCFactory()->createTable('Profile', 'Administrator');
//        $table->home_group = 'ns01';
//        $table->real_name = 'Robin Bigley';
//        $table->user_email = 'Robin@Bigley.me.uk';
//        $table->store();
//        return;

        return;
// index.php?option=com_ra_events&task=booking.createBooking&user_id=994&event_id=4
        $id = 1;
//        $this->table = Factory::getTable('#__ra_bookings', 'Administrator');
        if ($id > 0) {
            $this->table->load($id);
        }
        $this->confirmBooking();
//$this->cancel();


        return;

//
//        $this->toolsHelper->executeCommand($sql);
        return;
// index.php?option=com_ra_events&task=booking.createBooking&user_id=994&event_id=4
        $id = 1;
//        $this->table = Factory::getTable('#__ra_bookings', 'Administrator');
        if ($id > 0) {
            $this->table->load($id);
        }
        $this->confirmBooking();
    }

    public function test2() {
        $bookingHelper = new BookingHelper;
        // test acknowledgement
//        $booking_id = 103;
//        $bookingHelper->sendAcknowledgement($booking_id, 1);
//        return;
        // test invitation
        $website = 'http://127.0.0.0/';
        $user_id = 1; // charlie
        $event_id = 64; // dev machine / training event
        echo $bookingHelper->generateInvitation($website, $event_id, $user_id);
//        $token = $bookingHelper->generateInvitation($event_id, $user_id);
//        $target = 'index.php?option=com_ra_events&task=booking.processEmail&token=' . $token . ')';
//        echo $this->toolsHelper->buildLink($target, 'Go',true);
    }

}
