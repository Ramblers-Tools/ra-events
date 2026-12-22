<?php

/**
 * Contains functions used in the back end and the front end
 * 06/03/25 CB created from MailMan
 * 06/08/25 CB accept additional parameter to bookingHelper->showBookings
 * 11/09/25 CB Allow SuperUsers to make additional bookings from the front end
 * 23/09/25 CB extractBookings as table
 * 01/10/25 CB pass user_id to makeBookings
 * 03/10/25 CB message if can't find user for invitation
 * 02/11/25 CB lookupBooking
 * 03/11/25 CB accept menu_id in show_bookings
 * 05/11/25 CB allow for confirmed bookings without "confirmed by"
 * 14/11/25 CB correct display of booking date
 * 06/12/25 CB show special_request on extract & email notification
 * 22/02/26 CB ensure user is logged in showBookings, disallow selection of users for past events
 * 25/02/26 CB changes to confirmation email
 * 06/04/26 CB move button to the top of the screen
 * 03/08/26 CB use ToolsHelper to encode token
 * 15/11/26 RH booking counts no longer require a published event; no new bookings on one awaiting review
 * 09/12/26 RH money(): amounts paid shown with a pound sign
 * 09/12/26 RH iconTaskButton(): inline style on the form, as d-inline is not in every site template
 * 09/12/26 RH showState() takes amount_paid (recorded in com_ra_treasurer) instead of is_paid
 * 10/12/26 RH showBookings(): not logged in, a bookable future event shows a Log in to book button
 * 17/12/26 RH optional card payment: invitation in confirmation emails, card fields on getOwnedBooking
 * 17/12/26 RH cancelling a paid booking: refund reminder in the organiser, member and treasurer emails
 * 17/12/26 RH part payments: showState() takes the amount due and shows "Confirmed (Part paid)"; amountDueFor()
 * 17/12/26 RH showBookings(): no stray comma before "spaces available" when there are no bookings, no extra gap
 *             under the buttons, space between them; "Book someone else" / "Book myself" when the organiser sees both buttons
 * 15/11/26 RH showState(): coloured badges, "Confirmed (Unpaid)" when payment is due; getOwnedBooking returns is_paid/requires_payment
 * 16/11/26 CB change extract to CSV download
 * 29/11/26 CB remove diagnostic displays
 * 29/11/26 CB canManageBooking, iconTaskButton (POST form with token)
 * 07/12/26 CB encodeToken / decodeToken use com_ra_tools TokenHelper (encrypted), replacing encode / decode
 * 07/12/26 CB deleted validateUser (data load uses com_ra_tools PersonHelper)
 * 11/12/26 CB canBookForOthers; New Booking button for the organiser or a Super User
 * 11/12/26 CB sendAcknowledgement: the booker is always sent the acknowledgement; if the event's
 *             contact has no linked user, use the contact's own email or warn and skip the organiser
 * 11/12/26 CB unconfirmBooking: a Confirmed booking back to Provisional, emails the person booked;
 *             canViewBooking: the person booked, or anyone who may manage the event
 * 11/12/26 CB Select Users button removed (superseded by New Booking)
 * 11/12/26 CB Show emails button and unused showEmails removed (superseded by Show Reports)
 * 22/12/26 RH validateEmail(): email address quoted in the SQL; refuse if the lookup fails
*/

namespace Ramblers\Component\Ra_events\Site\Helpers;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use \Joomla\CMS\Helper\ContentHelper;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Ramblers\Component\Ra_events\Site\Helpers\EventsHelper;
use Ramblers\Component\Ra_tools\Site\Helpers\TokenHelper;
use Ramblers\Component\Ra_tools\Site\Helpers\ToolsHelper;
use Ramblers\Component\Ra_tools\Site\Helpers\ToolsTable;

class BookingHelper {

    protected $canDo;
    protected $current_user_id;
    public $fields_modified;
    public $message;
// database fields
    public $id;
    public $list_id;
    public $user_id;
    public $state;

    function __construct() {
        $this->id = 0;
        $this->list_id = 0;
        $this->user_id = 0;
        $this->state = 0;
//        $this->action = 'Failed';
        $this->message = '';
        $this->current_user_id = Factory::getApplication()->getSession()->get('user')->id;
        $this->toolsHelper = new ToolsHelper;
        $this->canDo = ContentHelper::getActions('com_ra_events');
    }

    /**
     * Replace the guest names held for a booking (multi-guest bookings only).
     *
     * @param   int    $booking_id
     * @param   array  $names  Guest names; blank entries are ignored
     */
    public function saveGuests($booking_id, $names) {
        $db = Factory::getDbo();
        $sql = 'DELETE FROM #__ra_booking_guests WHERE booking_id=' . (int) $booking_id;
        $this->toolsHelper->executeCommand($sql);

        $date = Factory::getDate('now', Factory::getConfig()->get('offset'))->toSql(true);
        foreach ($names as $name) {
            $name = trim($name);
            if ($name === '') {
                continue;
            }
            $sql = 'INSERT INTO #__ra_booking_guests (booking_id, name, created) VALUES (';
            $sql .= (int) $booking_id . ', ' . $db->quote($name) . ', ' . $db->quote($date) . ')';
            $this->toolsHelper->executeCommand($sql);
        }
    }

    /**
     * Guest names for a single booking, or an empty array if it has none
     * (a plain single-partner booking).
     *
     * @param   int  $booking_id
     * @return  array
     */
    public function guestNames($booking_id) {
        $sql = 'SELECT name FROM #__ra_booking_guests WHERE booking_id=' . (int) $booking_id . ' ORDER BY id';
        $rows = $this->toolsHelper->getRows($sql);
        if ($rows === false) {
            return array();
        }
        return array_map(function ($row) {
            return $row->name;
        }, $rows);
    }

    /**
     * Guest names for every booking on an event, keyed by booking_id - avoids
     * an N+1 query when listing many bookings at once (e.g. Show Bookings).
     *
     * @param   int  $event_id
     * @return  array  [booking_id => [name, ...]]
     */
    public function guestNamesForEvent($event_id) {
        $sql = 'SELECT g.booking_id, g.name FROM #__ra_booking_guests AS g ';
        $sql .= 'INNER JOIN #__ra_bookings AS b ON b.id = g.booking_id ';
        $sql .= 'WHERE b.event_id=' . (int) $event_id . ' ORDER BY g.id';
        $rows = $this->toolsHelper->getRows($sql);
        $result = array();
        if ($rows === false) {
            return $result;
        }
        foreach ($rows as $row) {
            $result[$row->booking_id][] = $row->name;
        }
        return $result;
    }

    public function bookingsForUser($user_id) {
        $sql = 'SELECT COUNT(id) FROM #__ra_bookings WHERE user_id=' . $user_id;
        return $this->toolsHelper->getValue($sql);
    }

    /**
     * The id of this user's live booking on an event, or 0 if they haven't got
     * one. Cancelled bookings (state -2) don't count, so somebody who cancelled
     * can book again.
     *
     * Used to stop a double-submitted form - or an impatient second click on a
     * Book button while a slow request is still running - creating a second
     * booking for the same person on the same event.
     *
     * @param   int  $event_id
     * @param   int  $user_id
     * @return  int
     */
    public function activeBookingId($event_id, $user_id) {
        $sql = 'SELECT id FROM #__ra_bookings ';
        $sql .= 'WHERE event_id=' . (int) $event_id;
        $sql .= ' AND user_id=' . (int) $user_id;
        $sql .= ' AND state != -2';
        $sql .= ' ORDER BY id LIMIT 1';
        $id = $this->toolsHelper->getValue($sql);
        return is_null($id) ? 0 : (int) $id;
    }

    /**
     * Load a booking (joined with its event) for the self-service Manage My
     * Booking feature, checking that the current user owns it. Single place
     * ownership is enforced for that feature - every entry point (the GET
     * view and both POST tasks) must call this rather than trusting a posted
     * event_id/user_id/state.
     *
     * @param   int  $booking_id
     * @return  object
     * @throws  \Exception
     */
    public function getOwnedBooking($booking_id) {
        $sql = 'SELECT b.id, b.event_id, b.user_id, b.num_places, b.partner, b.state, b.amount_paid, ';
        $sql .= 'e.title, e.event_date, e.bookable, e.multi_guest_enabled, e.max_guests, e.max_bookings, e.requires_payment, ';
        $sql .= 'e.card_payment_enabled, e.fee_per_place, e.booking_info ';
        $sql .= 'FROM #__ra_bookings AS b ';
        $sql .= 'INNER JOIN #__ra_events AS e ON e.id = b.event_id ';
        $sql .= 'WHERE b.id=' . (int) $booking_id;
        $item = $this->toolsHelper->getItem($sql);

        if (is_null($item)) {
            throw new \Exception('Booking not found', 404);
        }
        if ($this->current_user_id == 0) {
            throw new \Exception('You must be logged in to manage a booking', 403);
        }
        if ((int) $item->user_id !== (int) $this->current_user_id) {
            throw new \Exception('You are not authorised to manage this booking', 403);
        }

        return $item;
    }

    /**
     * The event organiser (the user linked to the event's contact) or anyone with
     * core.edit on com_ra_events may manage the bookings for an event
     */
    public function canManageEvent($event_id) {
        if ($this->current_user_id == 0) {
            return false;
        }
        if (ContentHelper::getActions('com_ra_events')->get('core.edit')) {
            return true;
        }
        $sql = 'SELECT c.user_id FROM #__ra_events AS e ';
        $sql .= 'INNER JOIN #__contact_details AS c ON c.id = e.contact_id ';
        $sql .= 'WHERE e.id=' . (int) $event_id;
        $organiser = (int) $this->toolsHelper->getValue($sql);
        return ($organiser > 0) && ($organiser === (int) $this->current_user_id);
    }

    /**
     * The event organiser (the user linked to the event's contact) or a Super User may
     * book someone else onto an event - the same rules as createBooking
     */
    public function canBookForOthers($event_id) {
        if ($this->current_user_id == 0) {
            return false;
        }
        if ($this->toolsHelper->isSuperuser()) {
            return true;
        }
        $sql = 'SELECT c.user_id FROM #__ra_events AS e ';
        $sql .= 'INNER JOIN #__contact_details AS c ON c.id = e.contact_id ';
        $sql .= 'WHERE e.id=' . (int) $event_id;
        $organiser = (int) $this->toolsHelper->getValue($sql);
        return ($organiser > 0) && ($organiser === (int) $this->current_user_id);
    }

    /**
     * Returns the booking (id, event_id, user_id, state) if the current user may manage it,
     * otherwise throws a 403
     */
    public function requireManageBooking($id) {
        $sql = 'SELECT id, event_id, user_id, state FROM #__ra_bookings WHERE id=' . (int) $id;
        $booking = $this->toolsHelper->getItem($sql);
        if (is_null($booking)) {
            throw new \Exception('Booking not found', 404);
        }
        if (!$this->canManageEvent($booking->event_id)) {
            throw new \Exception('You are not authorised to manage this booking', 403);
        }
        return $booking;
    }

    /**
     * Icon button that submits a POST form, with the form token, to a com_ra_events task
     * (equivalent of ToolsHelper::buildTaskButton, but keeping the ra-icon-btn style)
     */
    public function iconTaskButton($task, array $params, $icon, $title, $colour, $confirmMessage = '') {
        $e = static function ($value) {
            return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        };
        $out = '<form action="' . $e(Route::_('index.php?option=com_ra_events')) . '" method="post" class="d-inline" style="display: inline-block; margin: 0;"';
        if ($confirmMessage !== '') {
            $out .= ' onsubmit="return confirm(' . $e(json_encode($confirmMessage)) . ');"';
        }
        $out .= '>';
        $out .= '<input type="hidden" name="task" value="' . $e($task) . '">';
        foreach ($params as $name => $value) {
            $out .= '<input type="hidden" name="' . $e($name) . '" value="' . $e($value) . '">';
        }
        $out .= '<input type="hidden" name="' . Session::getFormToken() . '" value="1">';
        $out .= '<button type="submit" class="ra-icon-btn ' . $e($colour) . '" title="' . $e($title) . '">';
        $out .= '<span class="' . $e($icon) . '" aria-hidden="true"></span></button>';
        $out .= '</form>';
        return $out;
    }

    /**
     * An amount paid for display, e.g. £60.00; blank when nothing is recorded.
     * Not for CSV downloads, which keep the plain number.
     */
    /**
     * Fee per place x places, or null when the event has no fee set (then any
     * payment counts as paid in full, as before fees were recorded)
     */
    public static function amountDueFor($fee_per_place, $num_places) {
        $fee = round((float) $fee_per_place, 2);
        $places = (int) $num_places;
        return ($fee > 0 && $places >= 1) ? round($fee * $places, 2) : null;
    }

    /**
     * Paid in full? With no amount due known, anything above zero counts as paid.
     */
    public static function isFullyPaid($amount_paid, $amount_due = null) {
        $paid = (int) round((float) $amount_paid * 100);
        if ($paid <= 0) {
            return false;
        }
        if ($amount_due === null || (float) $amount_due <= 0) {
            return true;
        }
        return $paid >= (int) round((float) $amount_due * 100);
    }

    public static function money($amount) {
        if ($amount === null || $amount === '') {
            return '';
        }
        return '&pound;' . number_format((float) $amount, 2);
    }

    /**
     * Wrap a cell's icon buttons so they stay on one row: each POST button is its
     * own inline form, and a narrow Action column otherwise stacks them vertically
     */
    public static function actionsRow($buttons) {
        return '<span style="white-space: nowrap;">' . $buttons . '</span>';
    }

    /**
     * Confirm and Cancel buttons for a booking on the waiting list (POST with token)
     * Used by BookingController::showBookings and Booking_reportsController::waitingList
     */
    public function waitlistButtons($row, $menu_id, $overCapacity) {
        $post = ['id' => $row->id, 'Itemid' => $menu_id];
        $confirm = '';
        if ($overCapacity) {
            $confirm = 'Confirming this booking will take the event over its maximum allocated spaces. Continue?';
        }
        $actions = $this->iconTaskButton('booking.confirmBooking', $post, 'icon-ok', 'Confirm booking', 'ra-green', $confirm);
        $actions .= $this->iconTaskButton('booking.cancelBooking', $post, 'icon-trash', 'Cancel booking', 'ra-red', 'Are you sure you want to cancel this booking?');
        return $actions;
    }

    public function cancelBooking($id, $user_id) {
        if ($this->current_user_id == 0) {
            throw new \Exception('You must be logged in to cancel a booking', 403);
        }
        $date = Factory::getDate('now', Factory::getConfig()->get('offset'))->toSql(true);
        $sql = 'UPDATE #__ra_bookings SET state=-2, ';
        $sql .= 'cancelled_by=' . $this->current_user_id . ', ';
        $sql .= 'cancelled="' . $date . '" ';
        $sql .= 'WHERE id=' . $id;
        $this->toolsHelper->executeCommand($sql);
        $this->sendTransitionEmail($id, 'cancelled');
        $this->notifyRefundDue($id, $user_id);
    }

    /**
     * How a booking was paid, or null when nothing has been paid. The payment
     * method column is added by RA Treasurer, so it may not exist.
     *
     * @return  object|null  amount (float), method ('card', 'bank' or ''), booker, title, event_id
     */
    public function paymentForBooking($booking_id) {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $columns = $db->getTableColumns('#__ra_bookings');
        $method = isset($columns['payment_method']) ? 'b.payment_method' : "''";
        $sql = 'SELECT b.amount_paid, ' . $method . ' AS payment_method, b.event_id, e.title, ';
        $sql .= 'p.preferred_name AS booker ';
        $sql .= 'FROM #__ra_bookings AS b ';
        $sql .= 'INNER JOIN #__ra_events AS e ON e.id = b.event_id ';
        $sql .= 'LEFT JOIN #__ra_profiles AS p ON p.id = b.user_id ';
        $sql .= 'WHERE b.id=' . (int) $booking_id;
        $item = $this->toolsHelper->getItem($sql);
        if (is_null($item) || (float) $item->amount_paid <= 0) {
            return null;
        }
        $item->amount = (float) $item->amount_paid;
        $item->method = (string) $item->payment_method;
        return $item;
    }

    /**
     * For the organiser or treasurer: the booking has been paid, so cancelling
     * it may mean a refund. Blank when nothing has been paid.
     */
    public function refundNote($booking_id, $cancelled = false) {
        $payment = $this->paymentForBooking($booking_id);
        if (is_null($payment)) {
            return '';
        }
        $how = self::paymentMethodLabel($payment->method);
        $text = '<p><b>This booking has been paid:</b> ' . self::money($payment->amount);
        $text .= $how === '' ? '' : ' by ' . $how;
        $text .= '. ' . ($cancelled ? 'As it has been cancelled, a refund may be due. '
                        : 'If the booking is cancelled, a refund may be due. ');
        if ($payment->method === 'card') {
            $text .= 'Card payments are refunded in the Stripe dashboard (the treasurer can do this). ';
        } else {
            $text .= 'Please arrange any refund with the treasurer. ';
        }
        $text .= 'Once refunded, the treasurer should set the amount paid back to 0.00 in RA Treasurer.</p>';
        return $text;
    }

    public static function paymentMethodLabel($method) {
        switch ($method) {
            case 'card':
                return 'card';
            case 'bank':
                return 'bank transfer';
            default:
                return '';
        }
    }

    /**
     * A paid booking has just been cancelled: email the treasurer, and when
     * someone other than the member cancelled it, remind them on screen.
     */
    private function notifyRefundDue($booking_id, $booker_user_id) {
        $payment = $this->paymentForBooking($booking_id);
        if (is_null($payment)) {
            return;
        }
        $app = Factory::getApplication();
        $how = self::paymentMethodLabel($payment->method);
        if ((int) $booker_user_id !== (int) $this->current_user_id) {
            $message = 'This booking had been paid (' . self::money($payment->amount) . ($how === '' ? '' : ' by ' . $how) . '). ';
            $message .= $payment->method === 'card' ? 'Refund it in the Stripe dashboard if a refund is due. '
                    : 'Arrange any refund with the treasurer. ';
            $message .= 'The treasurer has been emailed.';
            $app->enqueueMessage($message, 'warning');
        }

        $to = '';
        if (ComponentHelper::isEnabled('com_ra_treasurer')) {
            $to = trim((string) ComponentHelper::getParams('com_ra_treasurer')->get('stripe_notify_email', ''));
        }
        if ($to === '') {
            $to = (string) $app->get('mailfrom');
        }
        if ($to === '') {
            return;
        }
        $subject = 'Paid booking cancelled: ' . $payment->booker . ', ' . $payment->title;
        $eventHelper = new EventsHelper;
        $body = $eventHelper->emailHeader($payment->event_id, '7');
        $body .= 'Dear Treasurer,<br>';
        $body .= 'The booking below has been cancelled.<br>';
        $body .= $this->refundNote($booking_id, true);
        $body .= $this->getBookingDetails($booking_id);
        try {
            $this->toolsHelper->sendEmail($to, $to, $subject, $body);
        } catch (\Throwable $exception) {
            // The cancellation itself has happened; a failed email must not undo it.
        }
    }

    public function confirmBooking($id) {
        if ($this->current_user_id == 0) {
            throw new \Exception('You must be logged in to confirm a booking', 403);
        }
        $date = Factory::getDate('now', Factory::getConfig()->get('offset'))->toSql(true);
        $date = Factory::getDate('now', Factory::getConfig()->get('offset'))->toSql(true);
        $sql = 'UPDATE #__ra_bookings SET state=1, ';
        $sql .= 'confirmed_by=' . $this->current_user_id . ', ';
        $sql .= 'confirmed="' . $date . '" ';
        $sql .= 'WHERE id=' . $id;
//        echo $sql;
        $this->toolsHelper->executeCommand($sql);
        $this->sendTransitionEmail($id, 'confirmed');
    }

    /**
     * Put a Confirmed booking back to Provisional, clearing who confirmed it and when
     */
    public function unconfirmBooking($id) {
        if ($this->current_user_id == 0) {
            throw new \Exception('You must be logged in to change a booking', 403);
        }
        $sql = 'UPDATE #__ra_bookings SET state=0, confirmed_by=0, confirmed=NULL ';
        $sql .= 'WHERE id=' . (int) $id . ' AND state=1';
        $this->toolsHelper->executeCommand($sql);
        $this->sendTransitionEmail($id, 'provisional');
    }

    /**
     * A booking may be seen by the person booked, or by anyone who may manage the event
     * (the organiser or anyone with core.edit - see canManageEvent)
     */
    public function canViewBooking($user_id, $event_id) {
        if ($this->current_user_id == 0) {
            return false;
        }
        if ((int) $user_id === (int) $this->current_user_id) {
            return true;
        }
        return $this->canManageEvent($event_id);
    }

    public function countActiveBookings($event_id) {
        // get any bookings, confirmed or provisional
        $sql = 'SELECT SUM(b.num_places) AS `tot` ';
        $sql .= 'FROM #__ra_events AS e ';
        $sql .= 'INNER JOIN #__ra_bookings AS b ON b.event_id = e.id  ';
        $sql .= 'WHERE e.id=' . (INT) $event_id . ' ';
        // No e.state filter: the event page is the only caller and can show an
        // unpublished event (to an editor, or its organiser while it awaits review),
        // which still needs its real count.
        return $this->toolsHelper->getValue($sql);
    }

    private function countBookingsSite($event_id) {
// Invoked from showBookings
// Find total number of bookings, return a descriptive string
        //$sql = 'SELECT SUM(b.num_places) AS num ';
        $sql = 'SELECT COUNT(b.id) AS num ';
        $sql .= 'FROM #__ra_bookings AS b ';
        $sql .= 'WHERE b.event_id=' . (INT) $event_id;
        $sql .= ' AND b.state != -2';
        $total = $this->toolsHelper->getValue($sql);
        if (is_null($total)) {
//            echo 'No bookings yet';
            return '0';
        } else {
            $total_message = "$total bookings found: ";
        }
// Get number for each status
        $sql = 'SELECT SUM(b.num_places) AS num, s.title ';
        $sql .= 'FROM #__ra_bookings AS b ';
        $sql .= 'INNER JOIN #__ra_event_states AS s ON s.id = b.state  ';
        $sql .= 'WHERE b.event_id=' . $event_id;
        $sql .= ' AND b.state != -2';
        $sql .= ' GROUP BY s.title';
        $sql .= ' ORDER BY s.seq';

        $rows = $this->toolsHelper->getRows($sql);
        $status_count = count($rows);
//        echo "$status_count different statuses<br>";

        $row_count = 0;
        $details = '';
        foreach ($rows as $row) {

            $row_count++;
            $details .= $this->statusDescription($row->num, $row->title);
            if (count($rows) == 1) { //All in the same status
                return $details;
            }
            if ($row_count == 1) {
                $details = $total_message . $details;
            }
            if ($row_count == $status_count) {
                return $details;
            }

            $details .= ' AND ';
        }
        // No bookings yet
        return '';
    }

    public function createBooking($event_id, $user_id, $state = 0, $partner = '', $guests = array()) {
//       die('Creating booking');
// invoked from BookingHelper
        if ($this->current_user_id == 0) {
            throw new \Exception('You must be logged in to make a booking', 403);
        }
// Validate input
        $sql = 'SELECT e.bookable, e.notify_organiser, c.user_id FROM #__ra_events AS e ';
        $sql .= 'INNER JOIN #__contact_details AS c ON c.id=e.contact_id ';
        $sql .= 'WHERE e.id=' . $event_id;
        $app = Factory::getApplication();
        $item = $this->toolsHelper->getItem($sql);
        if ($item->bookable == 0) {
            throw new \Exception('This event cannot be booked', 403);
        }

        // Guard against a second click on a Book button while the first request is
        // still running - hand back the booking that already exists instead of
        // creating a duplicate for the same person on the same event.
        $existing = $this->activeBookingId($event_id, $user_id);
        if ($existing > 0) {
            $this->message = 'A booking already exists';
            return $existing;
        }

        if (($app->isClient('administrator') || // We are in the backend
                $this->current_user_id == $item->user_id)   // Current user is the Organiser
                || ($this->toolsHelper->isSuperuser())      // Current user is a SuperUser
                || ($this->current_user_id == $user_id)) {  // Current user is self booking
            $table = $app->bootComponent('com_ra_events')->getMVCFactory()->createTable('Bookings', 'Administrator');
            $table->event_id = $event_id;
            $table->user_id = $user_id;
            $guests = array_values(array_filter(array_map('trim', $guests), function ($n) {
                        return $n !== '';
                    }));
            if (!empty($guests)) {
                $table->partner = '';
                $table->num_places = 1 + count($guests);
            } else {
                $table->partner = $partner;
                if ($partner == '') {
                    $table->num_places = 1;
                } else {
                    $table->num_places = 2;
                }
            }
            $table->state = $state;

            $result = $table->store();
            if (!$result) {
                $message = 'Unable to create booking record';
                return false;
            }
            if (!empty($guests)) {
                $this->saveGuests($table->id, $guests);
            }
            if ($state == 1) {
                $message = 'Confirmed booking created';
                return $table->id;
            }
            if ($state == -1) {
                $message = 'Added to the waiting list';
                $this->sendTransitionEmail($table->id, 'waitlisted');
                return $table->id;
            }
            $message = 'Provisional booking created';

// Check if bookings are to be notified to the organiser
            if ($this->item->notify_organiser == 1) {
// check not being booked by the organiser
                if ($this->current_user_id !== $user_id) {
// send a message to the organiser
                    $this->notifyOrganiser($event_id, $user_id);
                    $message .= ', notification sent to organiser';
                }
                $app->enqueueMessage($message, 'info');
            }
        } else {
            throw new \Exception('Only the organiser can make additional bookings', 403);
//            echo 'Sql ' . $sql . '<br>';
//            echo 'Current ' . $this->current_user_id . ', Contact ' . $item->user_id . '<br>';
//            echo "user $user_id ";
//            die;
        }
        return $table->id;
    }

    public function countBookings($id, $status = '') {
// Unles a status is given this return to number of provisional+confirmed bookings
        $sql = 'SELECT COUNT(id) ';
        $sql .= 'FROM #__ra_bookings ';
        $sql .= 'WHERE event_id=' . $id;

        if ($status == '') {
            $sql .= ' AND state in(0,1) ';
        } else {
            $sql .= ' AND state="' . $status . '"';
        }
//        return $sql;
        return $this->toolsHelper->getValue($sql);
    }

    /*
     * Tokens embedded in links sent by email, so that a User can book onto an Event
     * without logging on. They are created and validated by com_ra_tools TokenHelper,
     * which encrypts and authenticates them with the site's secret key, so they
     * cannot be read, altered or forged.
     *
     * The token carries the event id, the id of the invited user and a function code.
     * Events uses function codes TOKEN_FUNCTION_PREFIX . $mode (MailMan uses 30-35),
     * so a token issued by another component is rejected.
     *
     * Modes: 1 Book a place
     */
    const TOKEN_FUNCTION_PREFIX = '0';
    // Until this date (UTC), tokens in emails sent before the change to TokenHelper are still accepted
    const LEGACY_TOKEN_CUTOFF = '2027-02-01 00:00:00';

    /*
     * Returns an object with event_id, user_id, mode, num_days (days since the token
     * was issued) and legacy, or false if the token is not valid.
     */
    public function decodeToken($token) {
        $tokenHelper = new TokenHelper;
        $details = $tokenHelper->decodeToken($token);
        if ($details === false) {
            if (time() < strtotime(self::LEGACY_TOKEN_CUTOFF . ' UTC')) {
                return $this->decodeLegacyToken($token);
            }
            return false;
        }
        $function_code = (string) $details->function_code;
        if (substr($function_code, 0, 1) !== self::TOKEN_FUNCTION_PREFIX) {
            return false;
        }
        $mode = (int) substr($function_code, 1, 1);
        if ($mode !== 1 || $details->reference_id < 1 || $details->user_id < 1) {
            return false;
        }
        $result = new \stdClass;
        $result->event_id = (int) $details->reference_id;
        $result->user_id = (int) $details->user_id;
        $result->mode = $mode;
        $result->num_days = (int) $details->num_days;
        $result->legacy = false;
        return $result;
    }

    /*
     * Decodes a token generated by the old function encode, which was obfuscated
     * rather than encrypted (replaced December 2026). Only used until LEGACY_TOKEN_CUTOFF.
     *
     * The token was a series of chunks, each a one digit length followed by the value:
     * random number, event_id, date (dmY), mode, user_id, random number (900-999).
     * Each digit was then increased by 6 and written in hexadecimal,
     * the string reversed, and "E" appended.
     *
     * Returns the same object as decodeToken (with legacy true), or false.
     */
    private function decodeLegacyToken($token) {
        if (!is_string($token) || !preg_match('/^[6-9a-f]{12,}E$/', $token)) {
            return false;
        }
        $hex = strrev(substr($token, 0, -1));
        $digits = '';
        for ($i = 0; $i < strlen($hex); $i++) {
            $digits .= (string) (hexdec($hex[$i]) - 6);
        }
        $chunks = array();
        $pointer = 0;
        while ($pointer < strlen($digits)) {
            $length = (int) $digits[$pointer];
            if ($length < 1 || $pointer + 1 + $length > strlen($digits)) {
                return false;
            }
            $chunks[] = substr($digits, $pointer + 1, $length);
            $pointer += 1 + $length;
        }
        if (count($chunks) !== 6) {
            return false;
        }
        list(, $event_id, $dmy, $mode, $user_id, $random2) = $chunks;
        $event_id = (int) $event_id;
        $user_id = (int) $user_id;
        $mode = (int) $mode;
        $issued = \DateTime::createFromFormat('!dmY', $dmy, new \DateTimeZone('UTC'));
        if ($event_id < 1 || $user_id < 1 || $mode !== 1 || (int) $random2 < 900
                || strlen($dmy) !== 8 || $issued === false || $issued->format('dmY') !== $dmy) {
            return false;
        }
        $result = new \stdClass;
        $result->event_id = $event_id;
        $result->user_id = $user_id;
        $result->mode = $mode;
        $result->num_days = max(0, (int) floor((time() - $issued->getTimestamp()) / 86400));
        $result->legacy = true;
        $this->toolsHelper->createLog('RA Events', '19', $event_id, 'Legacy booking token accepted for user ' . $user_id);
        return $result;
    }

    /*
     * $event_id is the Event, $user_id the member being invited (never the current user,
     * since invitations are usually generated by a batch job).
     * Returns the token, or false if it could not be generated.
     */
    public function encodeToken($event_id, $user_id, $mode = 1) {
        $event_id = (int) $event_id;
        $user_id = (int) $user_id;
        $mode = (int) $mode;
        if ($event_id < 1 || $user_id < 1 || $mode !== 1) {
            $this->message = 'Invalid parameters for token: event ' . $event_id
                    . ', user ' . $user_id . ', mode ' . $mode;
            return false;
        }
        $tokenHelper = new TokenHelper;
        $token = $tokenHelper->encodeToken($user_id, self::TOKEN_FUNCTION_PREFIX . $mode, $event_id);
        if ($token === false) {
            $this->message = 'Unable to generate token: ' . $tokenHelper->error;
            $this->toolsHelper->createLog('RA Events', '19', $event_id, $this->message);
        }
        return $token;
    }

    public function extractBookings($event_id, $includeIce = null): string {
        $event_id = (int) $event_id;
        $sql = 'SELECT booking1, booking2, requires_ice FROM #__ra_events WHERE id=' . $event_id;
        $event = $this->toolsHelper->getItem($sql);
        if (!$event) {
            throw new \RuntimeException('Event not found.');
        }

        $showIce = (bool) $event->requires_ice && ($includeIce === null
            ? $this->canDo->get('core.edit')
            : (bool) $includeIce);
        $hasBooking1 = isset($event->booking1) && $event->booking1 !== '';
        $hasBooking2 = isset($event->booking2) && $event->booking2 !== '';

        $sql = 'SELECT b.id, b.user_id, b.partner, b.custom1, b.custom2, b.special_request, ';
        $sql .= 'b.state, b.created, b.amount_paid, p.home_group, p.preferred_name, g.name AS group_name, ';
        $sql .= 'i.contact_name AS ice_contact, i.relationship AS ice_relationship, i.phone AS ice_phone ';
        $sql .= 'FROM #__ra_bookings AS b ';
        $sql .= 'INNER JOIN #__ra_profiles AS p ON p.id = b.user_id ';
        $sql .= 'INNER JOIN #__users AS u ON u.id = b.user_id ';
        $sql .= 'LEFT JOIN #__ra_groups AS g ON g.code = p.home_group ';
        $sql .= 'INNER JOIN #__ra_events AS e ON e.id = b.event_id ';
        $sql .= 'LEFT JOIN #__ra_ice_contacts AS i ON i.user_id = b.user_id ';
        $sql .= 'WHERE b.event_id=' . $event_id . ' AND b.state IN (0, 1, -1) ';
        $sql .= 'ORDER BY b.state DESC, p.preferred_name, g.name';
        $rows = $this->toolsHelper->getRows($sql);
        $guestsByBooking = $this->guestNamesForEvent($event_id);

        $headers = ['Status', 'Name', 'Group', 'Booked', 'Paid', 'Guests'];
        if ($hasBooking1) {
            $headers[] = $event->booking1;
        }
        if ($hasBooking2) {
            $headers[] = $event->booking2;
        }
        if ($showIce) {
            $headers[] = 'ICE contact';
            $headers[] = 'Relationship';
            $headers[] = 'ICE phone';
        }
        $headers[] = 'Special requests';

        $csv = fopen('php://temp', 'r+');
        if ($csv === false) {
            throw new \RuntimeException('Unable to create the bookings CSV.');
        }

        try {
            if (fputcsv($csv, $headers, ',', '"', '', "\r\n") === false) {
                throw new \RuntimeException('Unable to write the bookings CSV header.');
            }

            foreach ((array) $rows as $row) {
                $status = [0 => 'Provisional', 1 => 'Confirmed', -1 => 'Waitlisted'][(int) $row->state] ?? 'Unknown';
                $guests = $guestsByBooking[$row->id] ?? [];
                $fields = [
                    $status,
                    $row->preferred_name,
                    $row->group_name,
                    $row->created,
                    $row->amount_paid,
                    $guests ? implode(', ', $guests) : $row->partner,
                ];

                if ($hasBooking1) {
                    $fields[] = $row->custom1;
                }
                if ($hasBooking2) {
                    $fields[] = $row->custom2;
                }
                if ($showIce) {
                    $fields[] = $row->ice_contact;
                    $fields[] = $row->ice_relationship;
                    $fields[] = $row->ice_phone;
                }
                $fields[] = $row->special_request;

                if (fputcsv($csv, $fields, ',', '"', '', "\r\n") === false) {
                    throw new \RuntimeException('Unable to write a bookings CSV row.');
                }
            }

            rewind($csv);
            $csvData = stream_get_contents($csv);
            if ($csvData === false) {
                throw new \RuntimeException('Unable to read the generated bookings CSV.');
            }

            return $csvData;
        } finally {
            fclose($csv);
        }
    }

    public function generateInvitation($event_id, $user_id) {
        $token = $this->encodeToken($event_id, $user_id, 1);
        if (JDEBUG) {
            echo "generateInvitation: event is $event_id, user is $user_id<br>";
//        echo "generateInvitation: token is $token<br>";
    }
        $sql = 'SELECT COUNT(id) FROM #__ra_profiles WHERE id=' . $user_id;
        if ($this->toolsHelper->getValue($sql) == 0) {
            Factory::getApplication()->enqueueMessage('No profile found for ' . $user_id, 'error');
            return 'Sorry, no profile information found for profile ' . $user_id;
        }

        $sql = 'SELECT id FROM #__ra_bookings ';
        $sql .= 'WHERE event_id=' . $event_id . ' AND user_id=' . $user_id;
        $booking_id = $this->toolsHelper->getValue($sql);
        if (!is_null($booking_id)) {
            return $this->getBookingDetails($booking_id);
        }
        if ($token === false) {
            return 'Sorry, unable to generate a booking link: please log in to the website to book';
        }
        $target = 'index.php?option=com_ra_events&task=booking.processEmail&token=' . $token;
        $sql = 'SELECT title FROM #__ra_events WHERE id=' . $event_id;
        if (JDEBUG) {
           echo "generateInvitation: target is $target<br>";
        }
        $title = $this->toolsHelper->getValue($sql);
        if (JDEBUG) {
            echo "generateInvitation: title is $title<br>";
        }
        $params = ComponentHelper::getParams('com_ra_tools');
        $website_base = rtrim($params->get('website'), '/') . '/';
        return $this->toolsHelper->buildLink($website_base . $target, 'Book place on ' . $title);
    }

    public function getBookingDetails($booking_id) {
        $sql = 'SELECT b.*, e.id, e.event_date, e.title, e.booking1, e.booking2, ';
        $sql .= 'e.contact_id, e.requires_payment, e.fee_per_place, b.num_places, p.preferred_name ';
        $sql .= 'FROM #__ra_bookings AS b ';
        $sql .= 'INNER JOIN #__ra_events AS e ON e.id = b.event_id ';
        $sql .= 'INNER JOIN #__contact_details AS c ON c.id = e.contact_id ';
        $sql .= 'LEFT JOIN #__ra_profiles AS p ON p.id = b.user_id ';
        $sql .= 'WHERE b.id=' . $booking_id;
        $item = $this->toolsHelper->getItem($sql);
        if (is_null($item)) {
            return 'Booking ' . $booking_id . ' not found';
        }

        $details .= 'The event details are as follows:<br>';
        $details .= '<div style="padding-left: 19px;">';
        $details .= '<b>Booking reference:</b>: ' . $booking_id . '/' . $item->event_id . '<br>';
        $details .= '<b>Event:</b> ' . $item->title . '<br>';
        $details .= '<b>Date:</b> ' . HTMLHelper::_('date', $item->event_date, 'd M y') . '<br>';
        $details .= '<h3>Your booking details:</h3>';
        $details .= '<b>Number of bookings:</b> ';
        $guests = $this->guestNames($booking_id);
        if ($item->num_places == 1) {
            $details .= '1';
        } elseif (!empty($guests)) {
            $details .= $item->num_places . ' - you plus ' . implode(', ', $guests);
        } else {
            $details .= '2 - you plus ' . $item->partner;
        }
        $details .= '<br>';
        if ($item->booking1 !== '') {
            $details .= '<b>' . $item->booking1 . ':</b> ' . $item->custom1 . '<br>';
        }
        if ($item->booking2 !== '') {
            $details .= '<b>' . $item->booking2 . ':</b> ' . $item->custom2 . '<br>';
        }

        $details .= BookingHelper::showState($item->state, $item->amount_paid, $item->requires_payment, false,
                        self::amountDueFor($item->fee_per_place, $item->num_places));

// Lookup the contact for the event
        $sql = 'SELECT p.preferred_name FROM `#__ra_profiles` AS p ';
        $sql .= 'LEFT JOIN #__contact_details AS c ON c.user_id = p.id ';
        $sql .= 'WHERE c.id=' . (int) $item->contact_id;
        $contact = $this->toolsHelper->getValue($sql);

        $details .= '<b>Organiser</b> ' . $contact;
        //       $target_email = 'index.php?option=com_ra_tools&task=system.eventOrganiser&id=' . $item->id;
        //$details .= $this->toolsHelper->buildLink($target_email, '<span class="icon-envelope" aria-hidden="true"></span>', false);
//        $details .= $this->toolsHelper->buildLink($target_email, 'Send email<span class="icon-envelope" aria-hidden="true"></span>', false);
        $details .= '<br>';

        $details .= '<b>Created:</b> ' . HTMLHelper::_('date', $item->created, 'd M y') . '<br>';
        if (!is_null($item->confirmed)) {
            $details .= '<b>Confirmed:</b> ' . HTMLHelper::_('date', $item->confirmed, 'd M y') . '<br>';
        }
        if (!is_null($item->cancelled)) {
            $details .= '<b>Cancelled:</b> ' . HTMLHelper::_('date', $item->cancelled, 'd M y') . '<br>';
        }
        $details .= '</div>';
        $details .= '<br>To make changes, please contact the organiser<br>';

        // If going to include a link, website address must be given from the component parameters
        $params = ComponentHelper::getParams('com_ra_events');
        $website = $params->get('website_base', '');
        if ($website !== '') {
            $website = ToolsHelper::addSlash($website);  // add a trailing slash if necessary
            $target_email = $website . 'index.php?option=com_ra_tools&task=system.eventOrganiser&id=' . $item->id;
            $details .= $this->toolsHelper->buildLink($target_email, 'Send email<span class="icon-envelope" aria-hidden="true"></span>', false);
            $details .= '<br>';

            $details .= 'To see the Terms and Conditions, visit the website using the link below<br>';
            $target = $website . 'index.php?option=com_ra_events&task=event.showTerms';
            $details .= $this->toolsHelper->buildLink($target, 'View Terms and Conditions', false);
            $details .= '<br>';
        }

        return $details;
    }

    public function isBooked($event_id, $user_id) {
        $sql = 'SELECT b.id FROM #__ra_bookings AS b ';
        $sql .= 'INNER JOIN #__ra_events AS e ON e.id = b.event_id ';
        $sql .= 'WHERE b.event_id=' . $event_id;
        $sql .= ' AND b.user_id=' . $user_id;
        $id = $this->toolsHelper->getValue($sql);
        if (is_null($id)) {
            return false;
        } else {
            return true;
        }
    }

    public function lookupBooking($event_id, $email) {
        // When sending an email to all Event attendees, included details of their booking
        $sql = 'SELECT b.id FROM #__ra_bookings AS b ';
        $sql .= 'INNER JOIN #__users AS u ON u.id = b.user_id ';
        $sql .= 'WHERE b.event_id=' . $event_id;
        $sql .= ' AND u.email="' . $email . '"';
        $id = $this->toolsHelper->getValue($sql);

        if (is_null($id)) {
            return '';
        } else {
//      Set the div for the booking details
            $params = ComponentHelper::getParams('com_ra_mailman');
            $booking_details = '<div style="background: ' . $params->get('colour_event', 'rgba(156, 200, 171, 0.4)') . ';';
            $booking_details .= ' border-radius: 5%; padding: 10px; "';
            $booking_details .= '>';
            $booking_details .= $this->getBookingDetails($id);
            $booking_details .= '</div>';
//            die('details=' . $booking_details);
            return $booking_details;
        }
    }

    public function lookupContact($id) {
// Finds the "Linked user" for the given contact
        $sql = 'SELECT user_id FROM #__contact_details WHERE id=' . (int) $id;
//       echo "$sql<br>";
        return $this->toolsHelper->getValue($sql);
    }

    public function lookupEmail($email) {
        $sql = 'SELECT id FROM #__users WHERE email="' . $email . '"';
        return $this->toolsHelper->getValue($sql);
    }

    public function lookupEvent($id) {
        $sql = 'SELECT title FROM #__ra_events WHERE id=' . $id;
        return $this->toolsHelper->getValue($sql);
    }

    public function lookupOrganiser($booking_id) {
        $sql = 'SELECT e.contact_id  ';
        $sql .= 'FROM #__ra_bookings AS b ';
        $sql .= 'INNER JOIN #__ra_events AS e ON e.id = b.event_id ';
        $sql .= 'WHERE b.id=' . $booking_id;
        $item = $this->toolsHelper->getItem($sql);
    }

    public function lookupPreferredname($id) {
        $sql = 'SELECT preferred_name FROM #__ra_profiles WHERE id=' . (int) $id;
//        echo "$sql<br>";
        $name = $this->toolsHelper->getValue($sql);
        if ((is_null($name)) || ($name == '')) {
            Factory::getApplication()->enqueueMessage('Preferred name not found for ' . $id, 'error');
            $sql = 'SELECT name FROM #__users WHERE id=' . (int) $id;
            return $this->toolsHelper->getValue($sql);
        } else {
            return $name;
        }
    }

    public function lookupUsername($id) {
        $sql = 'SELECT preferred_name FROM #__ra_profiles WHERE id=' . $id;
//        echo "$sql<br>";
        return $this->toolsHelper->getValue($sql);
    }

    private function sendTransitionEmail($booking_id, $kind) {
        $sql = 'SELECT b.event_id, e.title, p.preferred_name, u.email ';
        $sql .= 'FROM #__ra_bookings AS b ';
        $sql .= 'INNER JOIN #__ra_events AS e ON e.id = b.event_id ';
        $sql .= 'INNER JOIN #__ra_profiles AS p ON p.id = b.user_id ';
        $sql .= 'INNER JOIN #__users AS u ON u.id = b.user_id ';
        $sql .= 'WHERE b.id=' . (int) $booking_id;
        $item = $this->toolsHelper->getItem($sql);
        if (is_null($item)) {
            return false;
        }
        switch ($kind) {
            case 'confirmed':
                $record_type = '5';
                $subject = 'Your booking for ' . $item->title . ' has been confirmed';
                $intro = 'Your place has been confirmed.';
                break;
            case 'cancelled':
                $record_type = '7';
                $subject = 'Your booking for ' . $item->title . ' has been cancelled';
                $intro = 'Your booking has been cancelled.';
                break;
            case 'provisional':
                $record_type = '2';
                $subject = 'Your booking for ' . $item->title . ' is now provisional';
                $intro = 'Your booking has been changed from confirmed back to provisional. '
                        . 'The organiser will let you know when it is confirmed again.';
                break;
            case 'waitlisted':
                $record_type = '8';
                $subject = 'You have been added to the waiting list for ' . $item->title;
                $intro = 'You have been added to the waiting list for this event.';
                break;
            default:
                return false;
        }
        $eventHelper = new EventsHelper;
        $body = $eventHelper->emailHeader($item->event_id, $record_type);
        $body .= 'Dear ' . $item->preferred_name . ',<br>';
        $body .= $intro . '<br>';
        if ($kind === 'confirmed') {
            $body .= $this->cardPaymentInvitation($booking_id);
        }
        if ($kind === 'cancelled') {
            $payment = $this->paymentForBooking($booking_id);
            if (!is_null($payment)) {
                $body .= '<p>You paid ' . self::money($payment->amount) . ' for this booking. ';
                $body .= 'If a refund is due, the organiser or treasurer will arrange it';
                $body .= $payment->method === 'card' ? ' to the card you paid with.</p>' : '.</p>';
            }
        }
        $body .= $this->getBookingDetails($booking_id);
        $this->toolsHelper->sendEmail($item->email, $item->email, $subject, $body);
        return true;
    }

    /**
     * For the "booking confirmed" email: how much is due when the event has a
     * fee, plus a link to pay by card when card payment is offered. Blank otherwise.
     */
    private function cardPaymentInvitation($booking_id) {
        $sql = 'SELECT b.id, b.state, b.num_places, b.amount_paid, ';
        $sql .= 'e.event_date, e.bookable, e.requires_payment, e.card_payment_enabled, e.fee_per_place ';
        $sql .= 'FROM #__ra_bookings AS b ';
        $sql .= 'INNER JOIN #__ra_events AS e ON e.id = b.event_id ';
        $sql .= 'WHERE b.id=' . (int) $booking_id;
        $item = $this->toolsHelper->getItem($sql);
        if (is_null($item) || !CardPaymentHelper::hasAmountDue($item)) {
            return '';
        }
        if (!CardPaymentHelper::isPayable($item)) {
            return '<p><b>Amount due:</b> ' . self::money(CardPaymentHelper::balanceDue($item)) . '.</p>';
        }
        $website = (string) ComponentHelper::getParams('com_ra_events')->get('website_base', '');
        $website = $website !== '' ? ToolsHelper::addSlash($website) : Uri::root();
        $link = $website . 'index.php?option=com_ra_events&view=managebooking&id=' . (int) $booking_id;
        $text = '<p><b>Amount due:</b> ' . self::money(CardPaymentHelper::amountDue($item)) . '. ';
        $text .= 'You can pay by bank transfer as usual, or ';
        $text .= $this->toolsHelper->buildLink($link, 'pay by card on the website', false) . '.</p>';
        return $text;
    }

    /**
     * Notify the organiser that a member has cancelled their own Provisional/
     * Waitlisted booking via self-service Manage My Booking.
     *
     * @param   int  $booking_id
     */
    public function notifyOrganiserOfSelfCancellation($booking_id) {
        $this->sendOrganiserSelfServiceEmail($booking_id, 'cancelled');
    }

    /**
     * Notify the organiser that a member wishes to cancel their Confirmed
     * booking. The booking itself is left untouched - the organiser follows
     * up with the member and cancels it themselves from Show Bookings.
     *
     * @param   int  $booking_id
     */
    public function notifyOrganiserOfCancelRequest($booking_id) {
        $this->sendOrganiserSelfServiceEmail($booking_id, 'cancel_requested');
    }

    private function sendOrganiserSelfServiceEmail($booking_id, $kind) {
        $sql = 'SELECT e.id AS event_id, e.title, c.name AS organiser, uOrg.email AS organiser_email, ';
        $sql .= 'pBooker.preferred_name AS booker_name ';
        $sql .= 'FROM #__ra_bookings AS b ';
        $sql .= 'INNER JOIN #__ra_events AS e ON e.id = b.event_id ';
        $sql .= 'INNER JOIN #__contact_details AS c ON c.id = e.contact_id ';
        $sql .= 'INNER JOIN #__users AS uOrg ON uOrg.id = c.user_id ';
        $sql .= 'INNER JOIN #__ra_profiles AS pBooker ON pBooker.id = b.user_id ';
        $sql .= 'WHERE b.id=' . (int) $booking_id;
        $item = $this->toolsHelper->getItem($sql);
        if (is_null($item)) {
            return false;
        }

        if ($kind == 'cancelled') {
            $subject = $item->booker_name . ' has cancelled their booking for ' . $item->title;
            $intro = $item->booker_name . ' has cancelled their booking.';
        } else {
            $subject = $item->booker_name . ' wishes to cancel their confirmed booking for ' . $item->title;
            $intro = $item->booker_name . ' has a confirmed booking and would like to cancel it. ';
            $intro .= 'Please contact them to discuss, then cancel their booking from Show Bookings if agreed.';
        }

        $eventHelper = new EventsHelper;
        $body = $eventHelper->emailHeader($item->event_id, '9');
        $body .= 'Dear ' . $item->organiser . ',<br>';
        $body .= $intro . '<br>';
        $body .= $this->refundNote($booking_id, $kind == 'cancelled');
        $body .= $this->getBookingDetails($booking_id);
        $this->toolsHelper->sendEmail($item->organiser_email, $item->organiser_email, $subject, $body);
        return true;
    }

    public function sendAcknowledgement($booking_id, $mode) {
        // Always sends acknowledgement to the booker
        // If mode =2, also notifies the organiser

        $eventHelper = new EventsHelper;

        $sql = 'SELECT b.state, b.user_id, b.event_id, b.created, b.confirmed, b.cancelled, ';
        $sql .= 'e.title, e.event_date, ';
        $sql .= 'e.booking_info, e.max_bookings,e.booking1, e.booking2, ';
        $sql .= 'c.name AS `organiser`, c.email_to, p.preferred_name, u.email ';
        $sql .= 'FROM #__ra_bookings AS b ';
        $sql .= 'INNER JOIN #__ra_events AS e ON e.id=b.event_id ';
        // The organiser may be missing or not linked to a user: still acknowledge the booking
        $sql .= 'LEFT JOIN #__contact_details AS c ON c.id=e.contact_id ';
        $sql .= 'LEFT JOIN #__ra_profiles AS p ON p.id = c.user_id ';
        $sql .= 'LEFT JOIN #__users AS u ON u.id=c.user_id ';
        $sql .= 'WHERE b.id=' . (int) $booking_id;
        $item = $this->toolsHelper->getItem($sql);
        if (is_null($item)) {
            Factory::getApplication()->enqueueMessage('Booking not found for id ' . $booking_id, 'error');
            return false;
        }
        // Organiser's email: their linked user's, otherwise the contact record's own
        $item->email = trim((string) $item->email) !== '' ? $item->email : trim((string) $item->email_to);
        $item->organiser = (string) $item->organiser;
// get name and email of the booker
        $sql = 'SELECT p.preferred_name, u.email ';
        $sql .= 'FROM #__ra_profiles AS p ';
        $sql .= 'INNER JOIN #__users AS u ON u.id= p.id ';
        $sql .= 'WHERE p.id=' . $item->user_id;
        $new_booker = $this->toolsHelper->getItem($sql);
        if (is_null($new_booker)) {
            Factory::getApplication()->enqueueMessage('Booker not found for id ' . $item->user_id, 'error');
            return false;
        }
//       var_dump($new_booker);
//       die;
        if ($item->state == -1) {
            $title = 'You have been added to the waiting list for ' . $item->title;
            $body = $eventHelper->emailHeader($item->event_id, '8');
            $body .= 'Dear ' . $new_booker->preferred_name . ',<br>';
            $body .= 'You have been added to the waiting list for this event.<br>';
        } else {
            $title = 'Your provisional booking for ' . $item->title;
            $body = $eventHelper->emailHeader($item->event_id, '2');
            $body .= 'Dear ' . $new_booker->preferred_name . ',<br>';
            $body .= 'Thank you for your booking - it is currently provisional and will be confirmed by the organiser.<br>';
        }
        // Only shows anything for a confirmed booking that can be paid by card
        $body .= $this->cardPaymentInvitation($booking_id);
        $body .= $this->getBookingDetails($booking_id);

        // send the email
        $this->toolsHelper->sendEmail($new_booker->email, $item->email, $title, $body);

        if ($mode == 1) {
            return true; // Only send acknowledgement to booker
        }
        if ($item->email === '') {
            Factory::getApplication()->enqueueMessage('The organiser was not notified: the event\'s contact'
                    . ($item->organiser === '' ? '' : ' (' . $item->organiser . ')')
                    . ' has no linked user or email address', 'warning');
            return true;
        }
//=============================================================================
        // Send a message to the event organiser


        $body = $eventHelper->emailHeader($item->event_id, '3');
        $body .= 'Dear ' . $item->organiser . ',<br><br>';
        if ($item->state == 0) {
            $title = 'New booking for ' . $item->title;
            $body .= 'This is to notify you that there has been a new booking for your event ';
        } else {
            $title = 'Updated booking for ' . $item->title;
            $body .= 'This is to notify you that a booking has been updated for your event ';
        }
        $body .= '<b>' . $item->title . '</b>.<br><br>';
        /*
          . HTMLHelper::_('date', $item->created, 'H:i');
          $body .= ' on ' . HTMLHelper::_('date', $item->created, 'd M y') . '<br>';
         */
        // 08/12/25 should <br> be necessary?
        $body .= '<br> ' . $new_booker->preferred_name . ' made a booking at ' . HTMLHelper::_('date', $item->created, 'H:i');
        $body .= ' on ' . HTMLHelper::_('date', $item->created, 'd M y') . '<br><br>';
        $body .= 'The list of bookings is now:<br>';
//
        $sql = 'SELECT b.id, p.preferred_name, s.title, b.state, b.created, ';
        $sql .= 'b.num_places, b.partner, b.special_request, b.custom1, b.custom2 ';
        $sql .= 'FROM #__ra_profiles AS p ';
        $sql .= 'INNER JOIN #__ra_bookings AS b ON b.user_id=p.id ';
        $sql .= 'INNER JOIN #__ra_event_states AS s ON s.id = b.state ';
        $sql .= 'WHERE b.event_id=' . $item->event_id;
        $sql .= ' AND b.state != -2';
        $sql .= ' ORDER BY b.created';
        $rows = $this->toolsHelper->getRows($sql);
        $guestsByBooking = $this->guestNamesForEvent($item->event_id);

        $body .= '<table>';
        $body .= '<tr><th>Date</th><th>Name</th><th>Status</th><th>Places</th><th>Details</th></tr>';
        $provisional = 0;
        $confirmed = 0;
        $waitlisted = 0;
        foreach ($rows as $row) {
            if ($row->state == 0) {
                $provisional += $row->num_places;
            } elseif ($row->state == 1) {
                $confirmed += $row->num_places;
            } elseif ($row->state == -1) {
                $waitlisted += $row->num_places;
            }
            $body .= '<tr>';
            $body .= '<td>' . HTMLHelper::_('date', $row->created, 'd M y H:i') . '</td>';
            $body .= '<td>' . $row->preferred_name . '</td>';
            $body .= '<td>' . $row->title . '</td>';
            $body .= '<td>' . $row->num_places . '</td>';
            $guestNames = isset($guestsByBooking[$row->id]) ? implode(', ', $guestsByBooking[$row->id]) : $row->partner;
            $details = $guestNames . ', ' . $row->special_request;
            if ($item->booking1 !== '') {
                $details .= ',' . $row->custom1;
            }
            if ($item->booking2 !== '') {
                $details .= ',' . $row->custom2;
            }
            $body .= '<td>' . $details . '</td>';
            $body .= '</tr>';
        }
        $body .= '</table>';

        $body .= 'Total possible places: ' . $item->max_bookings . '<br>';
        $body .= 'Confirmed places: ' . $confirmed . '<br>';

        if ($confirmed + $provisional > $item->max_bookings) {
            $body .= '<div style="color: red;">' . 'Provisional places: ' . $provisional . ' <b>(Over subscribed!)</b></div>';
        } else {
            $body .= 'Provisional places: ' . $provisional;
        }
        $body .= '<br>Waitlisted places: ' . $waitlisted;
        //       if ($provisional > 0) {
        //           $body .= 'Logon to confirm these provisional bookings<br>';
        //       }
//        echo 'emailing to ' . $item->email . '<br>';
//      Log the email
        $user_id = Factory::getApplication()->getIdentity()->id;
        $date = Factory::getDate('now', Factory::getConfig()->get('offset'))->toSql(true);
        $db = Factory::getDbo();
        $query = $db->getQuery(true);
        $query
                ->insert($db->quoteName('#__ra_emails'))
                ->set('sub_system ="RA Events"')
                ->set('record_type=2')
                ->set('ref =' . $db->quote($item->event_id))
                ->set('date_sent =' . $db->quote($date))
                ->set('sender_name =' . $db->quote($new_booker->preferred_name))
                ->set('sender_email =' . $db->quote($new_booker->email))
                ->set('addressee_name =' . $db->quote($item->organiser))
                ->set('addressee_email =' . $db->quote($item->email))
                ->set('title =' . $db->quote($title))
                ->set('body =' . $db->quote($body))
                ->set('state =1')
                ->set('created =' . $db->quote($date))
                ->set('created_by =' . $db->quote($user_id));
        $db->setQuery($query);
        $return = $db->execute();
//        die;
// send the email
        $this->toolsHelper->sendEmail($item->email, $item->email, $title, $body);
    }

    public function showBookings($bookable, $event_id, $menu_id, $callback, $buttons = true) {
        /*
         * invoked from tmpl/event/default.php to generates a literal with details of
         * current bookings, plus action buttons as appropriate
         *
         * callback will the layout to list events, or an event_type_id
         */
// Check this event is bookable
        if ($bookable == 0) {
            return '';
        }
// get details of the Event
        // event_state is aliased because s.* can overwrite e.state
        $sql = 'SELECT e.*, c.user_id, s.*, e.state AS event_state ';
        $sql .= 'FROM #__ra_events AS e ';
        $sql .= 'LEFT JOIN #__contact_details AS c ON c.id = e.contact_id ';
        $sql .= 'LEFT JOIN #__ra_api_sites AS s ON s.id = e.api_site_id ';
        $sql .= 'WHERE e.id=' . (INT) $event_id . ' ';

        $event = $this->toolsHelper->getItem($sql);
        if (is_null($event)) {
            throw new \Exception('Event not found', 404);
        }

        // Check if event is in the future
        $event_date = new \DateTime($event->event_date);
        $today = new \DateTime('today');
        $is_future_event = ($event_date >= $today);
        // New bookings only on a published event (not one awaiting review)
        $is_open = ($event->event_state == 1);

        // get any bookings, confirmed or provisional
        $tot_bookings = $this->countActiveBookings($event_id);
// Get any confirmed bookings
        $sql = 'SELECT SUM(b.num_places) AS `tot` ';
        $sql .= 'FROM #__ra_events AS e ';
        $sql .= 'INNER JOIN #__ra_bookings AS b ON b.event_id = e.id  ';
        $sql .= 'WHERE e.id=' . (INT) $event_id . ' ';
        $sql .= 'AND b.state=1 ';
        $confirmed_bookings = $this->toolsHelper->getValue($sql);

        // Calculate provisional bookings
        $tot_places = is_null($tot_bookings) ? 0 : $tot_bookings;
        $confirmed_places = is_null($confirmed_bookings) ? 0 : $confirmed_bookings;
        $provisional_bookings = $tot_places - $confirmed_places;

        // Active places (confirmed + provisional only - excludes cancelled/waitlisted)
        $sql = 'SELECT SUM(num_places) AS `tot` FROM #__ra_bookings ';
        $sql .= 'WHERE event_id=' . $event_id . ' AND state IN (0,1)';
        $active_places = $this->toolsHelper->getValue($sql);
        $active_places = is_null($active_places) ? 0 : $active_places;
        $is_full = ($active_places >= $event->max_bookings);

//        echo $sql . '<br>';
        echo 'Total number of spaces ' . $event->max_bookings . '<br>';
        if (is_null($confirmed_bookings)) {
            $available = ' ' . $event->max_bookings;
        } else {
            $available = ' ' . ($event->max_bookings - $confirmed_bookings);
        }

// Find any existing bookings
        $details = $this->countBookingsSite($event_id);
        // No bookings yet gives an empty count, so no comma in front of the spaces
        $details .= (empty($details) ? '' : ', ') . trim($available);
        $details .= ($available > 1) ? ' spaces' : ' space';
        $details .= ' available';
        if ($buttons == false) {
// Admin application, just display the literal with no buttons
            return $details;
        }
        // See if this Event has been imported from another site
        if (!is_null($event->api_site_id)) {
//            $url = $sql;
            $details .= '<br>Event is being organised by <b>' . $event->title . '</b>, you must log in to their site to manage bookings';
            $link = $event->url . '/index.php?option=com_ra_events&view=event&id=' . $event->original_id;
            $details .= $this->toolsHelper->buildButton($link, 'Visit ', True, 'red');
            return $details;
        }

        if ($this->current_user_id == 0) {
            // Not logged in: say so, with a button to the login page that comes back here
            if ($is_future_event && $is_open) {
                $return = urlencode(base64_encode(Uri::getInstance()->toString()));
                $login = Route::_('index.php?option=com_users&view=login&return=' . $return, false);
                $details .= '<p style="margin-top: 8px;">Please log in to book a place on this event, or to manage your booking.</p>';
                $details .= '<div class="ra-event-actions">' . $this->toolsHelper->buildButton($login, 'Log in to book', false, 'teal') . '</div>';
            }
            return $details;
        }

// User is logged in

        $target = 'index.php?option=com_ra_events&Itemid=' . $menu_id;
        $action_buttons = '';
        if ($tot_bookings > 0) {
            $link = $target . '&task=booking.showBookings&event_id=' . $event_id;
            $action_buttons .= $this->toolsHelper->buildButton($link, 'Show Bookings', false, 'teal');
        }
        // The organiser or a Super User can book someone else onto the event
        $bookForOthers = ($is_future_event && $is_open && $this->canBookForOthers($event_id));
        if ($bookForOthers) {
            $new = $target . '&task=booking.newBooking&event_id=' . $event_id;
            $action_buttons = $this->toolsHelper->buildButton($new, 'Book someone else', false, 'darkgreen') . $action_buttons;
        }
        if ($action_buttons != '') {
            // Inline style: not every site template styles ra-event-actions
            $details .= '<div class="ra-event-actions" style="display: flex; flex-wrap: wrap; gap: 0.5rem; margin: 0.5rem 0 0.75rem;">'
                    . $action_buttons . '</div>';
        } else {
            $details .= '<br>';
        }

// See if current user has already booked
        $sql = 'SELECT b.id, s.title, b.created, b.created_by, b.confirmed, b.confirmed_by,  ';
        $sql .= 'b.cancelled, b.cancelled_by, b.state ';
        $sql .= 'FROM #__ra_bookings AS b ';
        $sql .= 'INNER JOIN #__ra_event_states AS s ON s.id = b.state  ';
        $sql .= 'WHERE b.event_id=' . $event_id;
        $sql .= ' AND b.user_id=' . $this->current_user_id;
        $sql .= ' AND b.state != -2';
        $sql .= ' ORDER BY b.created DESC';
//        echo $sql;
        $booking = $this->toolsHelper->getItem($sql);

        if (!is_null($booking)) {
// The current user has made a booking
            if ($booking->state == 0) {
                $details .= 'A provisional booking was made on ';
                $details .= $booking->created;
                $details .= ' by ';
                if ($booking->created_by == $this->current_user_id) {
                    $details .= 'you';
                } else {
                    $details .= $this->lookupPreferredname($booking->created_by);
                }
            } elseif ($booking->state == 1) {
                if ($booking->confirmed_by == 0) {
                    // Created as a confirmed booking
                    $details .= 'You have a confirmed booking';
                } else {
                    $details .= 'Your booking has been confirmed';
                    if (!is_null($booking->confirmed)) {
                        $details .= ' on ' . $booking->confirmed;
                    }
                    $details .= ' by ';
                    $details .= $this->lookupPreferredname($booking->confirmed_by);
                }
            } elseif ($booking->state == -2) {
                $details .= 'Your booking was cancelled on ';
                $details .= $booking->cancelled;
                $details .= ' by ';
                $details .= $this->lookupPreferredname($booking->cancelled_by);
            } elseif ($booking->state == -1) {
                $details .= 'You are on the waiting list, added on ';
                $details .= $booking->created;
            }

            $details .= '<br>';
            $manageTarget = $target . '&view=managebooking&id=' . $booking->id . '&event_id=' . $event_id;
            $details .= $this->toolsHelper->buildButton($manageTarget, 'Manage My Booking', false, 'grey');
            $details .= '<br>';
        } elseif (!$is_open) {
            if ($event->event_state == 0) {
                $details .= '<br>Bookings open once this event has been reviewed and published.<br>';
            } else {
                $details .= '<br>This event is not open for bookings.<br>';
            }
        } elseif ($is_future_event && !$is_full) {
            if (($event->max_bookings - $confirmed_bookings - $provisional_bookings ) < 2) {
                $details .= '<br><b>WARNING:</b> <b>If you make a booking, and the existing provisional bookings are accepted, ';
                $details .= 'yours may not be possible</b><br>';
            }
            $target .= '&task=booking.makeBooking';
            $target .= '&event_id=' . $event_id;
            $target .= '&user_id=' . $this->current_user_id;
            // Beside "Book someone else", make it clear this one books you
            $details .= $this->toolsHelper->buildButton($target, $bookForOthers ? 'Book myself' : 'Make a booking', False, 'red');
        } elseif ($is_future_event && $is_full && $event->waiting_list_enabled) {
            $target .= '&task=booking.joinWaitlist';
            $target .= '&event_id=' . $event_id;
            $target .= '&user_id=' . $this->current_user_id;
            $details .= $this->toolsHelper->buildButton($target, 'Add me to waiting list', False, 'red');
        }

        return $details;
    }

    public function showBookingsAdmin($bookable, $event_id) {
        if ($bookable == 0) {
            return '-';
        }


        $sql = 'SELECT SUM(num_places) FROM #__ra_bookings WHERE event_id=' . $event_id;
//        $details = "$sql<br>";
        $count = $this->toolsHelper->getValue($sql);
        $details = (is_null($count) ? '0' : $count);
        $sql = 'SELECT max_bookings FROM #__ra_events WHERE id=' . $event_id;
//        echo $sql;
        $details .= '/' . $this->toolsHelper->getValue($sql);
        if ($count > 0) {
            $target = 'administrator/index.php?option=com_ra_events&task=events.';
            $link = $target . 'showBookings&id=' . $event_id;
            $details .= $this->toolsHelper->imageButton('I', $link);
            $link = $target . 'extractBookings&id=' . $event_id;
            $details .= $this->toolsHelper->imageButton('D', $link);
        }
        return $details;
    }

    /**
     * A booking's status as a coloured badge. Green means nothing more to do;
     * amber/orange means someone needs to act (confirm a provisional booking,
     * or collect payment); blue is the wait list; grey is cancelled.
     * Inline styles, so it looks the same on the site, in the admin and in emails.
     *
     * @param   mixed    $state             Booking state (0, 1, -1, -2)
     * @param   mixed    $amount_paid       Amount paid, recorded in RA Treasurer; paid when above zero
     * @param   boolean  $requires_payment  Whether the event requires payment
     * @param   boolean  $plain             True for just the badge; false wraps it in
     *                                      a paragraph with a "Status:" label
     *
     * @return  string
     */
    public static function showState($state, $amount_paid = null, $requires_payment = false, $plain = false, $amount_due = null) {
        if ($state === '' || is_null($state)) {
            return '';
        }
        // background, text colour
        $green = array('#2e7d32', '#ffffff');
        if ($state == 0) {
            $colours = array('#ffc107', '#212529');   // amber
            $label = 'Provisional';
        } elseif ($state == 1) {
            if (!$requires_payment) {
                $colours = $green;
                $label = 'Confirmed';
            } elseif ((float) $amount_paid > 0 && !self::isFullyPaid($amount_paid, $amount_due)) {
                $colours = array('#8d5b00', '#ffffff');   // dark amber
                $label = 'Confirmed (Part paid)';
            } elseif ((float) $amount_paid > 0) {
                $colours = $green;
                $label = 'Confirmed (Paid)';
            } else {
                $colours = array('#c45500', '#ffffff');   // orange
                $label = 'Confirmed (Unpaid)';
            }
        } elseif ($state == -2) {
            $colours = array('#6c757d', '#ffffff');   // grey
            $label = 'Cancelled';
        } elseif ($state == -1) {
            $colours = array('#2f6c9f', '#ffffff');   // blue
            $label = 'Waitlisted';
        } else {
            $colours = array('#e9ecef', '#212529');
            $label = htmlspecialchars((string) $state);
        }
        $badge = '<span style="display:inline-block; padding:2px 8px; border-radius:10px; ';
        $badge .= 'font-weight:600; font-size:0.9em; white-space:nowrap; ';
        $badge .= 'background:' . $colours[0] . '; color:' . $colours[1] . ';">' . $label . '</span>';
        if ($plain) {
            return $badge;
        }
        return '<p><b>Status: </b>' . $badge . '</p>';
    }

    private function statusDescription($count, $status) {
        $details = $count . ' ' . $status;
        $details .= ' place';
        if ($count > 1) {
            $details .= 's';
        }
        return $details;
    }

    public function today() {
// Returns current date, formatted correctly
        $date = Factory::getDate('now', Factory::getConfig()->get('offset'));
        return substr($date->toSql(true), 0, 10);
    }

    public function validateEmail($id, $email) {
// invoked from profileform Controller when creating a new user
// ensures the given email is not already in use
        if ($id > 0) {
            return true;
        }
        $app = Factory::getApplication();
        $helper = New ToolsHelper;

        $sql = 'SELECT name,  block, requireReset FROM #__users ';
        $sql .= 'WHERE email=' . Factory::getContainer()->get(DatabaseInterface::class)->quote($email);
        $user = $helper->getItem($sql);
        if ($user === false) {
            $app->enqueueMessage('Unable to check the email address, please try again', 'error');
            return false;
        }
        if (!is_null($user)) {
            $message = '';
            if ($user->block == 1) {
                $message .= 'Blocked ';
            }
            $message .= 'User ' . $user->name . ' already present with this email address ';
            if ($user->requireReset == 1) {
                $message .= ' (Requires password reset)';
            }
            $app->enqueueMessage($message, 'error');
            return false;
        }
//        // Validate against profiles
//        $sql = 'SELECT home_group, preferred_name  FROM #__ra_profiles ';
//        $sql .= 'WHERE email="' . $email . '"';
//        $user = $helper->getItem($sql);
//        if (!is_null($user)) {
//            $message = '';
//
//            $message .= 'User ' . $user->name . ' already present with this email address ';
//
//            $app->enqueueMessage($message, 'error');
//            return false;
//        }
        return true;
    }

}
